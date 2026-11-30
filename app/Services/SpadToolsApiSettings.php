<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class SpadToolsApiSettings
{
    public const TABLE = 'spad_tools_api_settings';
    public const IMAGE_MODEL = 'gpt-image-2.6-flare';

    public static function connection(): array
    {
        $row = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->find(1) : null;
        $shared = SpadOpenAi::settings();
        $key = SpadOpenAi::key($shared);
        if ($row && $row->api_key_encrypted) {
            try {
                $key = Crypt::decryptString($row->api_key_encrypted);
            } catch (Throwable $error) {
                $key = null;
            }
        }
        $model = optional($shared)->model ?: 'gpt-4.1-mini';
        $fingerprint = $key ? hash_hmac('sha256', $key . "\0" . $model . "\0" . self::IMAGE_MODEL, (string) config('app.key')) : null;
        $verified = $fingerprint && $row && hash_equals((string) $row->verified_fingerprint, $fingerprint);
        return [
            'row' => $row,
            'key' => $key,
            'model' => $model,
            'defaults' => $shared,
            'fingerprint' => $fingerprint,
            'verified' => (bool) $verified,
            'active' => (bool) ($verified && $row->activated_at),
        ];
    }
}
