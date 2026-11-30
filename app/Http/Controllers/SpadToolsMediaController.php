<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SpadMediaProvider as Provider;
use App\Services\SpadToolsApiSettings as Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class SpadToolsMediaController extends Controller
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    private function customer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->currentAccessToken()->name ?? null) !== 'partner-token', 403);
        return $user;
    }

    private function connection(string $provider): array
    {
        $connection = Settings::connection($provider);
        abort_unless($connection['active'], 503, 'کلید این سرویس باید در پنل مدیریت تأیید و فعال شود.');
        return $connection;
    }

    public function status(Request $request, string $provider)
    {
        $this->customer($request);
        return $this->result(['configured' => Settings::connection($provider)['active']]);
    }

    private function image(Request $request, bool $video): array
    {
        $rules = ['consent' => 'accepted', 'image' => ['required', 'file', 'mimetypes:image/jpeg,image/png', 'max:' . ($video ? 3072 : 6144)]];
        if ($video) $rules['brief'] = 'required|string|min:4|max:700';
        $data = $request->validate($rules);
        $bytes = file_get_contents($data['image']->getRealPath());
        $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        $mime = $info['mime'] ?? null;
        abort_unless($info && $info[0] > 0 && $info[1] > 0 && $info[0] * $info[1] <= 12000000
            && in_array($mime, ['image/png', 'image/jpeg'], true), 422, 'تصویر PNG یا JPG معتبر وارد کنید.');
        return [$bytes, $mime, $data['brief'] ?? null];
    }

    public function removeBackground(Request $request)
    {
        $this->customer($request);
        $connection = $this->connection('removebg');
        [$bytes, $mime] = $this->image($request, false);
        try {
            $response = Provider::removebg($connection['key'])
                ->attach('image_file', $bytes, $mime === 'image/png' ? 'input.png' : 'input.jpg', ['Content-Type' => $mime])
                ->post(Provider::REMOVEBG . '/removebg', ['size' => 'preview', 'format' => 'png']);
            $result = $response->successful() ? $response->body() : '';
            $info = $result !== '' && strlen($result) <= 8000000 ? @getimagesizefromstring($result) : false;
        } catch (Throwable $error) {
            $info = false;
        }
        abort_unless(($info['mime'] ?? null) === 'image/png', 502, 'سرویس حذف پس‌زمینه خروجی معتبر نداد.');
        return $this->result(['png' => base64_encode($result)]);
    }

    public function startVideo(Request $request)
    {
        $user = $this->customer($request);
        $connection = $this->connection('runway');
        [$bytes, $mime, $brief] = $this->image($request, true);
        try {
            $response = Provider::runway($connection['key'])->post(Provider::RUNWAY . '/image_to_video', [
                'model' => 'gen4.5', 'promptImage' => 'data:' . $mime . ';base64,' . base64_encode($bytes),
                'promptText' => 'Create a real estate listing clip based on the input photo. Preserve the property features. Camera motion: ' . $brief,
                'ratio' => '1280:720', 'duration' => 5,
            ]);
            $id = $response->successful() ? $response->json('id') : null;
        } catch (Throwable $error) {
            $id = null;
        }
        abort_unless(is_string($id) && preg_match(self::UUID, $id), 502, 'سرویس ویدئو کار تولید را نپذیرفت.');
        $handle = (string) Str::uuid();
        Cache::put('spad-tools:video:' . $handle, [
            'owner' => $user->getAuthIdentifier(), 'id' => $id, 'connection' => $connection['fingerprint'],
        ], 86400);
        return $this->result(['id' => $handle, 'status' => 'pending'], 202);
    }

    public function videoStatus(Request $request, string $job)
    {
        $user = $this->customer($request);
        $record = Cache::get('spad-tools:video:' . $job);
        abort_unless($record && $record['owner'] === $user->getAuthIdentifier(), 404);
        $connection = $this->connection('runway');
        abort_unless(hash_equals($record['connection'], $connection['fingerprint']), 409, 'اتصال سرویس پس از ثبت درخواست تغییر کرده است.');
        try {
            $response = Provider::runway($connection['key'])->get(Provider::RUNWAY . '/tasks/' . $record['id']);
            $status = $response->successful() ? $response->json('status') : null;
        } catch (Throwable $error) {
            $status = null;
        }
        abort_unless(is_string($status), 502, 'وضعیت ویدئو در دسترس نیست.');
        if ($status === 'SUCCEEDED') {
            $url = $response->json('output.0');
            $parts = is_string($url) && strlen($url) <= 8192 ? parse_url($url) : false;
            abort_unless(($parts['scheme'] ?? null) === 'https' && !empty($parts['host'])
                && !isset($parts['pass']) && !isset($parts['user']) && !isset($parts['port']),
                502, 'پیوند خروجی ویدئو معتبر نیست.');
            return $this->result(['status' => 'succeeded', 'url' => $url]);
        }
        return $this->result(['status' => in_array($status, ['FAILED', 'CANCELED', 'CANCELLED'], true) ? 'failed' : 'pending']);
    }

    private function result(array $data, int $status = 200)
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
