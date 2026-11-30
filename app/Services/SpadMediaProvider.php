<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

final class SpadMediaProvider
{
    public const RUNWAY = 'https://api.dev.runwayml.com/v1';
    public const REMOVEBG = 'https://api.remove.bg/v1.0';

    public static function runway(string $key)
    {
        return Http::withToken($key)->withHeaders(['X-Runway-Version' => '2024-11-06'])->acceptJson()
            ->withOptions(['connect_timeout' => 5, 'allow_redirects' => false])->timeout(20);
    }

    public static function removebg(string $key)
    {
        return Http::withHeaders(['X-Api-Key' => $key])
            ->withOptions(['connect_timeout' => 5, 'allow_redirects' => false])->timeout(30);
    }

    public static function verify(string $provider, string $key): bool
    {
        if ($provider === 'runway') {
            $response = self::runway($key)->get(self::RUNWAY . '/organization');
            return $response->successful() && is_numeric($response->json('creditBalance'));
        }
        $response = self::removebg($key)->acceptJson()->get(self::REMOVEBG . '/account');
        return $response->successful() && is_array($response->json('data.attributes'));
    }
}
