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
        $low = self::bound($market['range_low'] ?? null);
        $high = self::bound($market['range_high'] ?? null);
        if ($low !== null && $high !== null && $low > $high) {
            $low = $high = null;
        }
        // Average unrounded prices per m². A single bound cannot establish a midpoint.
        $unit = $low !== null && $high !== null ? ($low + $high) / 2 : $market['price_per_m2'];

        return [
            'estimated_total_toman' => $amount($unit, $area),
            'price_per_m2_toman' => $amount($unit),
            'range_low_toman' => $low !== null ? $amount($low, $area) : null,
            'range_high_toman' => $high !== null ? $amount($high, $area) : null,
        ];
    }

    private static function bound($value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) && $value > 0 ? (float) $value : null;
    }
}
