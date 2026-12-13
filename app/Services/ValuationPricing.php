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
        // Prefer the lower sale price per m². Some market records have no usable range.
        $low = $market['range_low'] ?? null;
        if (!is_numeric($low) || $low <= 0 || $low > $market['price_per_m2']
            || (isset($market['range_high']) && $low > $market['range_high'])) {
            $low = null;
        }
        $unit = $low ?? $market['price_per_m2'];
        $total = $amount($unit, $area);

        return [
            'estimated_total_toman' => $total,
            'price_per_m2_toman' => $amount($unit),
            'range_low_toman' => $low !== null ? $total : null,
            'range_high_toman' => !empty($market['range_high']) ? $amount($market['range_high'], $area) : null,
        ];
    }
}
