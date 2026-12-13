<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ValuationActivity
{
    public const TABLE = 'spad_valuation_events';
    public const DAYS = 90;

    public static function fingerprint(string $field, ?string $value): ?string
    {
        return $value ? hash_hmac('sha256', "spad:valuation:{$field}:{$value}", config('app.key')) : null;
    }

    /**
     * Only validated fields and the server's own result. Never persist a bearer
     * token, valuation receipt, quote token, raw provider payload or street address.
     */
    public static function record($user, array $input, JsonResponse $response, ?array $receipt = null, bool $cached = false): JsonResponse
    {
        if (!$user instanceof User) return $response;

        try {
            $isPostal = isset($input['postal_code']);
            $result = $response->isSuccessful() ? $response->getData(true)['data'] : [];
            $address = $isPostal ? ($result['address'] ?? []) : ($receipt['details'] ?? []);
            $postal = $isPostal ? (string) $input['postal_code'] : ($receipt['postal_code'] ?? null);
            $mobile = (string) $user->mobile;
            $details = [
                'mobile' => $mobile,
                'postal_code' => $postal,
                'location' => Arr::only($address, ['province', 'city', 'district', 'town']),
                'property' => Arr::only($input, ['area_m2', 'place_id', 'rooms', 'age', 'parking', 'elevator']),
                'result' => Arr::only($result, [
                    'place_name', 'match_level', 'estimated_total_toman', 'price_per_m2_toman',
                    'range_low_toman', 'range_high_toman', 'coverage', 'data_points',
                ]),
            ];
            DB::table(self::TABLE)->insert([
                'user_id' => $user->getKey(),
                'created_at' => now(),
                'source' => $input['source'] ?? 'unknown',
                'stage' => $isPostal ? 'postal' : 'estimate',
                'status_code' => $response->getStatusCode(),
                'from_cache' => $cached,
                'property_kind' => $input['property_kind'] ?? null,
                'mobile_hash' => self::fingerprint('mobile', $mobile),
                'postal_hash' => self::fingerprint('postal', $postal),
                'details_encrypted' => Crypt::encryptString(json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            ]);
        } catch (\Throwable $error) {
            // Do not leak query bindings, or cause a second billable lookup.
            Log::warning('SPAD valuation activity could not be recorded', ['type' => get_class($error)]);
        }
        return $response;
    }

    public static function prune(): void
    {
        DB::table(self::TABLE)->where('created_at', '<', now()->subDays(self::DAYS))->delete();
    }
}
