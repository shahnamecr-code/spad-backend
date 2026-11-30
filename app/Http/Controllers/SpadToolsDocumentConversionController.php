<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SpadMediaProvider as Provider;
use App\Services\SpadToolsApiSettings as Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class SpadToolsDocumentConversionController extends Controller
{
    private const TOOLS = [
        329 => ['pdf', 'docx'],
        330 => ['docx', 'pdf'],
        331 => ['xlsx', 'pdf'],
        348 => ['heic', 'jpg'],
        361 => ['dwg', 'pdf'],
        366 => ['dwg', 'pdf'],
        368 => ['dwg', 'dxf'],
    ];

    private function customer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->currentAccessToken()->name ?? null) !== 'partner-token', 403);
        return $user;
    }

    private function connection()
    {
        $state = Settings::connection('cloudconvert');
        abort_unless($state['active'], 503, 'CloudConvert باید در پنل مدیریت تأیید و فعال شود.');
        return $state;
    }

    private function formatIsValid(string $format, string $bytes): bool
    {
        switch ($format) {
            case 'pdf':
                return substr($bytes, 0, 5) === '%PDF-';
            case 'docx':
            case 'xlsx':
                return substr($bytes, 0, 4) === "PK\x03\x04";
            case 'dwg':
                return preg_match('/^AC10\d{2}/D', substr($bytes, 0, 6)) === 1;
            case 'heic':
                return substr($bytes, 4, 4) === 'ftyp'
                    && preg_match('/heic|heix|hevc|hevx|mif1|msf1/', substr($bytes, 8, 60)) === 1;
            default:
                return false;
        }
    }

    public function create(Request $request, int $tool)
    {
        $owner = $this->customer($request)->getAuthIdentifier();
        abort_unless(isset(self::TOOLS[$tool]), 404);
        $state = $this->connection();
        $data = $request->validate(['consent' => 'accepted', 'file' => 'required|file|max:6144']);
        [$input, $output] = self::TOOLS[$tool];
        $file = $data['file'];
        $bytes = file_get_contents($file->getRealPath());
        abort_unless(strtolower($file->getClientOriginalExtension()) === $input
            && is_string($bytes) && $this->formatIsValid($input, $bytes), 422, 'امضا یا پسوند فایل با فرمت ورودی سازگار نیست.');
        try {
            $provider = Provider::cloudconvert($state['key'])->post(Provider::CLOUDCONVERT . '/jobs', [
                'tasks' => [
                    'source' => ['operation' => 'import/base64', 'file' => base64_encode($bytes), 'filename' => 'input.' . $input],
                    'convert' => ['operation' => 'convert', 'input' => 'source', 'input_format' => $input, 'output_format' => $output, 'filename' => 'spad-output.' . $output],
                    'download' => ['operation' => 'export/url', 'input' => 'convert', 'inline' => $tool === 361, 'archive_multiple_files' => true],
                ],
            ]);
            $id = $provider->successful() ? $provider->json('data.id') : null;
        } catch (Throwable $error) {
            $id = null;
        }
        abort_unless(is_string($id) && Str::isUuid($id), 502, 'سرویس تبدیل درخواست را نپذیرفت.');
        $job = (string) Str::uuid();
        Cache::put('spad-tools:convert:' . $job, ['owner' => $owner, 'id' => $id, 'key' => $state['fingerprint']], 86400);
        return $this->reply(['id' => $job, 'status' => 'pending'], 202);
    }

    public function status(Request $request, string $job)
    {
        $owner = $this->customer($request)->getAuthIdentifier();
        $record = Cache::get('spad-tools:convert:' . $job);
        abort_unless($record && $record['owner'] === $owner, 404);
        $state = $this->connection();
        abort_unless(hash_equals($record['key'], $state['fingerprint']), 409, 'تنظیمات کلید این کار تغییر کرده است.');
        try {
            $response = Provider::cloudconvert($state['key'])->get(Provider::CLOUDCONVERT . '/jobs/' . $record['id']);
            $data = $response->successful() ? $response->json('data') : null;
        } catch (Throwable $error) {
            $data = null;
        }
        abort_unless(is_array($data) && is_string($data['status'] ?? null), 502, 'وضعیت تبدیل در دسترس نیست.');
        if ($data['status'] === 'error') return $this->reply(['status' => 'failed']);
        if ($data['status'] !== 'finished') return $this->reply(['status' => 'pending']);
        $url = null;
        foreach (($data['tasks'] ?? []) as $task) {
            if (($task['name'] ?? null) === 'download') {
                $url = $task['result']['files'][0]['url'] ?? null;
                break;
            }
        }
        $parts = is_string($url) && strlen($url) <= 8192 ? parse_url($url) : false;
        abort_unless(($parts['scheme'] ?? null) === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']), 502, 'پیوند خروجی معتبر نیست.');
        return $this->reply(['status' => 'succeeded', 'url' => $url]);
    }

    private function reply(array $data, int $status = 200)
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
