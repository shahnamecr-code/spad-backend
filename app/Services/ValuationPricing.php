<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class ValuationPricing
{
    public const TABLE = 'spad_valuation_pricing';

    public static function current(): object
    {
        return DB::table(self::TABLE)->where('id', 1)->first()
            ?? throw new \RuntimeException('Missing valuation pricing configuration');
    }

    /** Apply one rate to fresh sale data. Never reprice an already issued quote. */
    public static function quote(array $market, float $area): array
    {
        $bps = (int) self::current()->increase_bps;
        $amount = static function (float $price, float $units = 1) use ($bps): int {
            // Round once per amount, without multiplying a rounded unit price.
            $base = $price * $units;
            return (int) round($bps ? $base * (10000 + $bps) / 10000 : $base);
        };
        return [
            'estimated_total_toman' => $amount($market['price_per_m2'], $area),
            'price_per_m2_toman' => $amount($market['price_per_m2']),
            'range_low_toman' => !empty($market['range_low']) ? $amount($market['range_low'], $area) : null,
            'range_high_toman' => !empty($market['range_high']) ? $amount($market['range_high'], $area) : null,
        ];
    }
}
