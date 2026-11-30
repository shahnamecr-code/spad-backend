<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SpadToolsApiSettings as Settings;
use App\Services\SpadMediaProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SpadToolsApiSettingsController extends Controller
{
    private function authorizeSettings(): void
    {
        $admin = auth('admin')->user();
        abort_unless($admin && $admin->roles()->where('name', 'Super Admin')->exists(), 403);
        abort_unless(Schema::hasTable(Settings::TABLE), 503, 'جدول تنظیمات ابزارخانه هنوز نصب نشده است.');
    }

    private function state(string $provider, array $extra = [])
    {
        $connection = Settings::connection($provider);
        $row = $connection['row'];
        return response()->json(['data' => $extra + [
            'source' => $provider !== 'openai' || ($row && $row->api_key_encrypted) ? 'dedicated' : 'shared',
            'key_configured' => (bool) $connection['key'],
            'text_model' => $connection['model'],
            'image_model' => Settings::IMAGE_MODEL,
            'verified' => $connection['verified'],
            'active' => $connection['active'],
            'activation_expires_at' => $connection['verified'] ? optional($row)->activation_expires_at : null,
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function show(string $provider = 'openai')
    {
        $this->authorizeSettings();
        return $this->state($provider);
    }

    private function change(string $provider, callable $action)
    {
        $this->authorizeSettings();
        $lock = Cache::lock('spad-tools-api-settings:edit:' . $provider, 45);
        abort_unless($lock->get(), 409, 'یک تغییر دیگر در حال انجام است.');
        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    public function save(Request $request, string $provider = 'openai')
    {
        return $this->change($provider, function () use ($request, $provider) {
            $data = $request->validate([
                'source' => $provider === 'openai' ? 'required|in:shared,dedicated' : 'required|in:dedicated',
                'api_key' => 'nullable|string|min:12|max:300|regex:/^[!-~]+$/D',
            ]);
            $existing = Settings::connection($provider)['row'];
            $key = $data['source'] === 'shared' ? null : optional($existing)->api_key_encrypted;
            if ($data['source'] === 'dedicated' && !empty($data['api_key'])) {
                $key = Crypt::encryptString(trim($data['api_key']));
            }
            abort_if($data['source'] === 'dedicated' && !$key, 422, 'کلید اختصاصی را وارد کنید.');
            if ($key !== optional($existing)->api_key_encrypted) {
                DB::table(Settings::TABLE)->updateOrInsert(['id' => Settings::PROVIDERS[$provider]], [
                    'api_key_encrypted' => $key,
                    'verified_fingerprint' => null, 'verified_at' => null,
                    'activation_hash' => null, 'activation_expires_at' => null, 'activated_at' => null,
                ]);
            }
            return $this->state($provider);
        });
    }

    public function verify(string $provider = 'openai')
    {
        return $this->change($provider, function () use ($provider) {
            $connection = Settings::connection($provider);
            abort_unless($connection['key'], 422, 'ابتدا کلید اختصاصی یا مشترک فعال را تنظیم کنید.');
            try {
                if ($provider === 'openai') {
                    $client = Http::withToken($connection['key'])->acceptJson()->timeout(10)->withOptions(['connect_timeout' => 4]);
                    foreach (array_unique([$connection['model'], Settings::IMAGE_MODEL]) as $model) {
                        $response = $client->get('https://api.openai.com/v1/models/' . rawurlencode($model));
                        if (!$response->successful() || $response->json('id') !== $model) {
                            throw new \RuntimeException('model-access-unverified');
                        }
                    }
                } elseif (!SpadMediaProvider::verify($provider, $connection['key'])) {
                    throw new \RuntimeException('media-key-unverified');
                }
            } catch (Throwable $error) {
                DB::table(Settings::TABLE)->where('id', Settings::PROVIDERS[$provider])->update([
                    'verified_fingerprint' => null, 'verified_at' => null, 'activated_at' => null,
                    'activation_hash' => null, 'activation_expires_at' => null,
                ]);
                return response()->json(['message' => 'سرویس کلید یا دسترسی حساب را تأیید نکرد.'], 422)
                    ->header('Cache-Control', 'private, no-store');
            }

            abort_unless(Settings::connection($provider)['fingerprint'] === $connection['fingerprint'], 409, 'اتصال در زمان بررسی تغییر کرد.');
            $code = strtoupper(bin2hex(random_bytes(8)));
            DB::table(Settings::TABLE)->updateOrInsert(['id' => Settings::PROVIDERS[$provider]], [
                'verified_fingerprint' => $connection['fingerprint'], 'verified_at' => now(),
                'activation_hash' => password_hash($code, PASSWORD_DEFAULT),
                'activation_expires_at' => now()->addMinutes(30), 'activated_at' => null,
            ]);
            return $this->state($provider, ['activation_code' => $code]);
        });
    }

    public function activate(Request $request, string $provider = 'openai')
    {
        return $this->change($provider, function () use ($request, $provider) {
            $data = $request->validate(['activation_code' => 'required|string|size:16']);
            $connection = Settings::connection($provider);
            $row = $connection['row'];
            abort_unless($connection['verified'] && $row->activation_hash && $row->activation_expires_at
                && Carbon::parse($row->activation_expires_at)->isFuture()
                && password_verify(strtoupper($data['activation_code']), $row->activation_hash),
                422, 'کد فعال‌سازی نامعتبر یا منقضی است.');
            DB::table(Settings::TABLE)->where('id', Settings::PROVIDERS[$provider])->update([
                'activated_at' => now(), 'activation_hash' => null, 'activation_expires_at' => null,
            ]);
            return $this->state($provider);
        });
    }

    public function deactivate(string $provider = 'openai')
    {
        return $this->change($provider, function () use ($provider) {
            DB::table(Settings::TABLE)->where('id', Settings::PROVIDERS[$provider])->update([
                'activated_at' => null, 'activation_hash' => null, 'activation_expires_at' => null,
            ]);
            return $this->state($provider);
        });
    }
}
