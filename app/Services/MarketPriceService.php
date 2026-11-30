<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Public Iranian market prices. No API key, visitor-side provider access or
 * extrapolated prices. All quote values are in toman except the USD gold ounce.
 *
 * The existing gold-currency page expects coin values in thousands of toman
 * and multiplies by 1000. Keep that compatibility contract until the frontend
 * can be upgraded independently; other values are already in toman.
 */
class MarketPriceService
{
    private const URL = 'https://nerkhara.com/api/v1/latest.json';
    private const PROVIDER = 'NerkhAra';
    private const PROVIDER_URL = 'https://nerkhara.com/';
    private const CACHE_PREFIX = 'market_ticker:nerkhara_v1';
    private const CACHE_SECONDS = 600;
    private const LAST_GOOD_SECONDS = 172800;
    private const MAX_QUOTE_AGE_SECONDS = 7200;

    private $settingsCache = null;

    public function getTickerData(): array
    {
        $enabled = $this->isEnabled('market_ticker_enabled', true);
        $refresh = $this->refreshSeconds();
        if (!$enabled) {
            return ['enabled' => false, 'configured' => true, 'refresh_seconds' => $refresh,
                'source_status' => 'disabled', 'items' => []];
        }

        $snapshot = Cache::get(self::CACHE_PREFIX . ':snapshot');
        if (is_array($snapshot) && isset($snapshot['items']) && is_array($snapshot['items'])) {
            return $this->reply($snapshot['items'], $refresh, $snapshot['status'] ?? 'cached');
        }

        $lastGood = Cache::get(self::CACHE_PREFIX . ':last_good', []);
        $lastGood = is_array($lastGood) ? $lastGood : [];

        if (Cache::get(self::CACHE_PREFIX . ':backoff')) {
            return $this->reply($lastGood, $refresh, 'unavailable');
        }

        if (!Cache::add(self::CACHE_PREFIX . ':mutex', 1, 45)) {
            return $this->reply($lastGood, $refresh, 'refreshing');
        }

        try {
            $items = [];
            try {
                $payload = Http::acceptJson()->withUserAgent('SPAD-Estate-Market/1.0')
                    ->timeout(15)->get(self::URL)->throw()->json();
                if (!is_array($payload) || ($payload['api'] ?? null) !== 'nerkhara/v1'
                    || !is_array($payload['items'] ?? null)) {
                    throw new \RuntimeException('Invalid upstream JSON');
                }
                $items = $this->normalizeOpenMarket($payload['items']);
                $keys = array_column($items, 'key');
                foreach (['usd', 'gold_18'] as $required) {
                    if ($this->isEnabled('market_ticker_' . $required) && !in_array($required, $keys, true)) {
                        $items = [];
                        break;
                    }
                }
            } catch (Throwable $error) {
                Log::warning('NerkhAra upstream failed.', ['exception_type' => get_class($error)]);
            }

            if (count($items) === 0) {
                Cache::put(self::CACHE_PREFIX . ':backoff', 1, 300);
                $this->cacheSnapshot($lastGood, 'unavailable', 300);
                return $this->reply($lastGood, $refresh, 'unavailable');
            }

            Cache::put(self::CACHE_PREFIX . ':last_good', $items, self::LAST_GOOD_SECONDS);
            Cache::forget(self::CACHE_PREFIX . ':backoff');
            $this->cacheSnapshot($items, 'live', $refresh);
            return $this->reply($items, $refresh, 'live');
        } finally {
            Cache::forget(self::CACHE_PREFIX . ':mutex');
        }
    }

    private function cacheSnapshot(array $items, string $status, int $seconds): void
    {
        Cache::put(self::CACHE_PREFIX . ':snapshot',
            ['items' => $items, 'status' => $status], $seconds);
    }

    private function reply(array $items, int $refresh, string $status): array
    {
        return [
            'enabled' => true,
            'configured' => true, // No key is needed for the public feed.
            'refresh_seconds' => $refresh,
            'source_status' => $status,
            'provider' => self::PROVIDER,
            'provider_url' => self::PROVIDER_URL,
            'items' => array_values($items),
        ];
    }

    private function normalizeOpenMarket(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $byId[$row['id']] = $row;
            }
        }

        $definitions = [
            'usd' => ['دلار', 'market_ticker_usd', 'usd'],
            'eur' => ['یورو', 'market_ticker_eur', 'eur'],
            'gbp' => ['پوند انگلیس', 'market_ticker_gbp', 'gbp'],
            'usdt' => ['تتر', 'market_ticker_usdt', 'usdt'],
            'aed' => ['درهم امارات', 'market_ticker_aed', 'aed'],
            'try' => ['لیر ترکیه', 'market_ticker_try', 'try'],
            'gold_18' => ['طلای ۱۸ عیار', 'market_ticker_gold_18', 'gold-18k'],
            'gold_24' => ['طلای ۲۴ عیار', 'market_ticker_gold_24', 'gold-24k'],
            'gold_ounce' => ['انس طلا', 'market_ticker_gold_ounce', 'xau'],
            'mesghal_gold' => ['مثقال طلا', 'market_ticker_mesghal_gold', 'gold-mesghal'],
            'new_coin' => ['سکه جدید', 'market_ticker_new_coin', 'coin-emami'],
            'old_coin' => ['سکه قدیم', 'market_ticker_old_coin', 'coin-bahar-azadi'],
            'half_coin' => ['نیم سکه', 'market_ticker_half_coin', 'coin-half'],
            'quarter_coin' => ['ربع سکه', 'market_ticker_quarter_coin', 'coin-quarter'],
        ];
        $now = time();
        $items = [];

        foreach ($definitions as $key => $definition) {
            [$label, $setting, $id] = $definition;
            if (!$this->isEnabled($setting, true)) {
                continue;
            }
            $row = $byId[$id] ?? null;
            $unit = $key === 'gold_ounce' ? 'USD' : 'IRT';
            if (!is_array($row) || ($row['stale'] ?? null) !== false || ($row['unit'] ?? null) !== $unit) {
                continue;
            }
            $raw = $row['price'] ?? null;
            if (!is_numeric($raw) || !is_finite((float) $raw) || (float) $raw <= 0) {
                continue;
            }
            // The individual quote timestamp, not the feed publication timestamp.
            $timestamp = is_string($row['updated_utc'] ?? null)
                ? strtotime($row['updated_utc'] . ' UTC') : false;
            if (!$timestamp || $timestamp > $now + 300 ||
                $timestamp < $now - self::MAX_QUOTE_AGE_SECONDS) {
                continue;
            }

            $factor = in_array($key, ['new_coin', 'old_coin', 'half_coin', 'quarter_coin'], true)
                ? 0.001 : 1.0;
            // The feed reports a percentage, while clients expect an absolute change.
            $percent = $row['change_pct'] ?? null;
            $change = is_numeric($percent) && is_finite((float) $percent) && $percent > -100
                ? (float) $raw * $percent / (100 + $percent) : null;
            $items[] = [
                'key' => $key,
                'label' => $label,
                'value' => (float) $raw * $factor,
                'change' => $change === null ? null : $change * $factor,
                'timestamp' => $timestamp,
            ];
        }
        return $items;
    }

    private function refreshSeconds(): int
    {
        // Ignore legacy 2-hour Navasan quota settings; this feed is keyless.
        $configured = (int) $this->setting('market_ticker_refresh_seconds', self::CACHE_SECONDS);
        return $configured >= 3600 ? self::CACHE_SECONDS
            : max(300, min(1800, $configured ?: self::CACHE_SECONDS));
    }

    private function isEnabled(string $code, bool $default = true): bool
    {
        $value = $this->setting($code, $default ? '1' : '0');
        return !in_array((string) $value, ['0', 'false', 'off', 'no', ''], true);
    }

    private function setting(string $code, $default = null)
    {
        if ($this->settingsCache === null) {
            $this->settingsCache = [];
            $settings = Setting::query()->where('group', 'market_ticker')->get();
            foreach ($settings as $setting) {
                $this->settingsCache[$setting->code] = $setting->value;
            }
        }
        return array_key_exists($code, $this->settingsCache)
            ? $this->settingsCache[$code] : $default;
    }
}
