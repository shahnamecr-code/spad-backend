<?php

namespace App\Http\Controllers;

use App\Services\ApiIrClient;
use App\Services\NemudaPropertyMarket;
use App\Services\ValuationActivity;
use Illuminate\Http\Request;
use App\Services\ValuationPricing;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

class PropertyValuationController extends Controller
{
    public function summary(NemudaPropertyMarket $market)
    {
        try {
            return response()->json(['status' => true, 'data' => $market->summary()]);
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => 'داده‌های نمودا موقتاً در دسترس نیستند.'], 503);
        }
    }

    public function children(Request $request, NemudaPropertyMarket $market, int $placeId)
    {
        if ($placeId < 1) abort(404);
        try {
            return response()->json(['status' => true, 'data' => $market->children($placeId)]);
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => 'فهرست شهرها یا محله‌ها قابل دریافت نیست.'], 503);
        }
    }

    public function rent(Request $request, NemudaPropertyMarket $market, int $placeId)
    {
        $data = $request->validate([
            'property_kind' => ['required','in:apartment,house,shop,office'],
            'area_m2' => ['required','numeric','between:10,10000'],
        ]);
        $kind = $data['property_kind'];
        $area = (float) $data['area_m2'];
        return response()->json(['status'=>true,'data'=>$market->rentEstimate($placeId,$kind,$area,
            ['area'=>$this->areaBucket($kind,$area)])]);
    }

    /**
     * The only billable API.ir call in this flow. Authenticated users alone
     * can request their postal address; reuse a 15-minute per-user receipt.
     */
    public function postalLookup(Request $request, ApiIrClient $api, NemudaPropertyMarket $market)
    {
        $input = $request->validate([
            'postal_code' => ['required', 'regex:/^[0-9]{10}$/D'],
            'consent' => ['required', 'accepted'],
            'source' => ['sometimes', 'string', 'in:valuation,acceptance'],
        ]);
        $user = $request->user();
        $postal = (string) $input['postal_code'];
        $recentKey = 'spad:valuation:recent:' . $user->id . ':' .
            hash_hmac('sha256', $postal, config('app.key'));
        $existing = Cache::get($recentKey);
        $cached = is_array($existing);
        // Cached results must never consume the paid provider budget.
        $response = $cached
            ? response()->json(['status' => true, 'data' => $existing])->header('Cache-Control', 'private, no-store')
            : $this->resolvePostal($user, $postal, $recentKey, $api, $market);
        if ($response->isSuccessful()) {
            $body = $response->getData(true);
            // The form only needs choices, including for previously cached lookups.
            $body['data']['neighborhoods'] = array_map(
                fn ($place) => Arr::only($place, ['id', 'name']), $body['data']['neighborhoods'] ?? []
            );
            $response->setData($body);
        }
        return ValuationActivity::record($user, $input, $response, null, $cached);
    }

    private function resolvePostal($user, string $postal, string $recentKey, ApiIrClient $api, NemudaPropertyMarket $market)
    {
        // Only real, uncached API.ir calls consume the paid-provider budget.
        // This is intentionally per authenticated user, not shared by IP.
        $budgetKey = 'spad:valuation:paid-postal-hour:' . (int) $user->id;
        if (RateLimiter::tooManyAttempts($budgetKey, 10)) {
            $retry = max(1, RateLimiter::availableIn($budgetKey));
            return response()->json([
                'status' => false,
                'message' => 'سقف استعلام کدپستی جدید برای حساب شما تکمیل شده است. استعلام‌های موفق اخیر همچنان قابل استفاده‌اند؛ بعداً دوباره تلاش کنید.',
            ], 429)->header('Retry-After', (string) $retry)
                ->header('Cache-Control', 'private, no-store');
        }
        RateLimiter::hit($budgetKey, 3600);

        try {
            $address = $api->execute('property-apiir-postal-code-pro', ['postalCode' => $postal], $user);
            if (!is_array($address)) throw new RuntimeException('پاسخ کدپستی معتبر نیست.', 502);
            $province = trim((string) ($address['province'] ?? ''));
            $city = trim((string) ($address['city'] ?? ''));
            if (!$province || !$city) throw new RuntimeException('استان و شهر در پاسخ کدپستی مشخص نبود.', 422);

            // Never return arbitrary third-party fields, national identifiers or
            // raw response metadata; the minimum address required for review only.
            $details = [];
            foreach (['province', 'city', 'town', 'district', 'street', 'street2',
                      'number', 'floor', 'sideFloor', 'buildingName', 'address'] as $field) {
                if (isset($address[$field]) && is_scalar($address[$field]))
                    $details[$field] = mb_substr(trim((string) $address[$field]), 0, 240);
            }
            if (isset($address['lat']) && is_numeric($address['lat']) &&
                isset($address['long']) && is_numeric($address['long'])) {
                $lat = (float) $address['lat'];
                $long = (float) $address['long'];
                if ($lat >= 24 && $lat <= 40 && $long >= 43 && $long <= 64) {
                    $details['lat'] = $lat;
                    $details['long'] = $long;
                }
            }

            $token = Str::random(48);
            $record = [
                'user_id' => (int) $user->id,
                'postal_code' => $postal,
                'details' => $details,
                'province' => $province,
                'city' => $city,
            ];
            Cache::put('spad:valuation:receipt:' . $token, $record, now()->addMinutes(15));
            // The user can review the address before selecting valuation details.
            $cityPlace = null;
            $neighborhoods = [];
            try {
                $cityPlace = $market->matchCity($province, $city);
                if ($cityPlace) {
                    $children = $market->children((int) $cityPlace['id']);
                    $neighborhoods = array_slice($children['places'] ?? [], 0, 250);
                }
            } catch (\Throwable $ignored) {
                // Do not repeat a billable postal lookup because a FREE market
                // request is unavailable. The estimate can resolve later.
            }
            $reply = [
                'lookup_token' => $token,
                'address' => $details,
                'city_place' => $cityPlace ? [
                    'id' => (int) $cityPlace['id'], 'name' => $cityPlace['name'],
                ] : null,
                'neighborhoods' => $neighborhoods,
                'expires_in_seconds' => 900,
                'match_level' => $cityPlace ? 'city' : 'unmatched',
            ];
            Cache::put($recentKey, $reply, now()->addMinutes(15));
            return response()->json(['status' => true, 'data' => $reply])->header('Cache-Control', 'private, no-store');
        } catch (RuntimeException $e) {
            $status = (int) $e->getCode();
            if ($status < 400 || $status > 599) $status = 503;
            return response()->json(['status' => false, 'message' => $e->getMessage()], $status);
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => 'استعلام کدپستی فعلاً انجام نشد.'], 503);
        }
    }

    public function estimate(Request $request, NemudaPropertyMarket $market)
    {
        $data = $request->validate([
            'lookup_token' => ['required', 'string', 'size:48', 'regex:/^[A-Za-z0-9]+$/D'],
            'source' => ['sometimes', 'string', 'in:valuation,acceptance'],
            'place_id' => ['nullable', 'integer', 'min:1'],
            'property_kind' => ['required', 'in:apartment,house,land,shop,office'],
            'area_m2' => ['required', 'numeric', 'between:10,10000'],
            'rooms' => ['nullable', 'in:1,2,3plus'],
            'age' => ['nullable', 'in:new,mid,old'],
            'parking' => ['nullable', 'in:yes,no'],
            'elevator' => ['nullable', 'in:yes,no'],
        ]);
        $record = Cache::get('spad:valuation:receipt:' . $data['lookup_token']);
        if (!is_array($record) || ($record['user_id'] ?? null) !== (int) $request->user()->id) {
            $response = response()->json(['status' => false, 'message' => 'اعتبار استعلام کدپستی پایان یافته؛ دوباره کدپستی را بررسی کنید.'], 410);
            return ValuationActivity::record($request->user(), $data, $response);
        }

        $response = $this->resolveEstimate($request, $data, $record, $market);
        ValuationActivity::record($request->user(), $data, $response, $record);
        if ($response->isSuccessful()) {
            // Keep market bands and unit prices in the admin report and signed quote only.
            $body = $response->getData(true);
            $body['data'] = Arr::except($body['data'], ['range_low_toman', 'range_high_toman', 'price_per_m2_toman']);
            $response->setData($body);
        }
        return $response;
    }

    private function resolveEstimate(Request $request, array $data, array $record, NemudaPropertyMarket $market)
    {
        try {
            $cityPlace = $market->matchCity($record['province'], $record['city']);
            if (!$cityPlace) {
                return response()->json(['status' => false,
                    'message' => 'برای شهر این کدپستی هنوز تطبیق مطمئن با پوشش نمودا پیدا نشد؛ قیمت حدسی نمایش داده نمی‌شود.'], 422);
            }
            $placeId = (int) ($data['place_id'] ?? $cityPlace['id']);
            $placeName = $cityPlace['name'];
            $level = 'city';
            if ($placeId !== (int) $cityPlace['id']) {
                $children = $market->children((int) $cityPlace['id']);
                $match = collect($children['places'] ?? [])->firstWhere('id', $placeId);
                if (!$match) {
                    return response()->json(['status' => false, 'message' => 'محله انتخاب‌شده متعلق به شهر تأییدشده نیست.'], 422);
                }
                $placeName = $match['name'];
                $level = 'neighborhood';
            }
            $kind = $data['property_kind'];
            $area = (float) $data['area_m2'];
            $facets = [
                'dealType' => 'sell',
                'propertyKind' => $kind,
                'area' => $this->areaBucket($kind, $area),
            ];
            if (in_array($kind, ['apartment', 'office', 'house'], true) && !empty($data['age']))
                $facets['age'] = $data['age'];
            if ($kind === 'apartment' && !empty($data['rooms']))
                $facets['rooms'] = $data['rooms'];
            if (in_array($kind, ['apartment', 'office'], true) && !empty($data['parking']))
                $facets['parking'] = $data['parking'];
            if ($kind === 'apartment' && !empty($data['elevator']))
                $facets['elevator'] = $data['elevator'];

            $provider = $market->place($placeId, $facets);
            $prices = $market->priceDetails($provider);
            if (!$prices || $prices['coverage'] === 'none') {
                return response()->json(['status' => false,
                    'message' => 'برای این نوع ملک و مشخصات، داده کافی در نمودا منتشر نشده است. برای برآورد دقیق‌تر فیلترهای اختیاری را کاهش دهید.'], 422);
            }

            $valuation = ValuationPricing::quote($prices, $area) + [
                'place_id' => $placeId,
                'place_name' => $placeName,
                'match_level' => $level,
                'province' => $record['province'],
                'city' => $record['city'],
                'property_kind' => $kind,
                'area_m2' => $area,
                'data_points' => $prices['data_points'],
                'coverage' => $prices['coverage'],
                'computed_at' => $prices['computed_at'],
                'window_days' => $prices['window_days'],
                'source' => 'نمودا',
                'source_url' => $market->urlForPlace($placeId),
                'caution' => 'این قیمت پیشنهادی است و جایگزین کارشناسی رسمی ملک نمی‌شود.',
            ];
            // Issue a short-lived, unguessable, user-bound saving receipt.
            // Clients cannot alter the postcode, market source or quoted price.
            $quoteToken = Str::random(48);
            Cache::put('spad:asset:quote:' . $quoteToken, [
                'user_id' => (int) $request->user()->id,
                'postal_code' => $record['postal_code'],
                'address' => $record['details'],
                'province' => $record['province'],
                'city' => $record['city'],
                'filters' => [
                    'rooms' => $data['rooms'] ?? null,
                    'age' => $data['age'] ?? null,
                    'parking' => $data['parking'] ?? null,
                    'elevator' => $data['elevator'] ?? null,
                ],
                'valuation' => $valuation,
            ], now()->addMinutes(30));
            return response()->json([
                'status' => true,
                'data' => $valuation + ['quote_token' => $quoteToken],
            ])->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $e) {
            return response()->json(['status' => false,
                'message' => 'داده‌های بازار برای این ملک در دسترس نیستند؛ هیچ قیمت ساختگی نمایش داده نمی‌شود.'], 503);
        }
    }

    private function areaBucket(string $kind, float $area): string
    {
        $cutoffs = [
            'apartment' => [[60, 'lt60'], [80, '60-80'], [100, '80-100'], [150, '100-150'], [INF, 'gte150']],
            'house' => [[100, 'lt100'], [150, '100-150'], [250, '150-250'], [INF, 'gte250']],
            'land' => [[250, 'lt250'], [500, '250-500'], [1000, '500-1000'], [10000, '1000-10000'], [INF, 'gte10000']],
            'shop' => [[20, 'lt20'], [40, '20-40'], [80, '40-80'], [INF, 'gte80']],
            'office' => [[60, 'lt60'], [100, '60-100'], [200, '100-200'], [INF, 'gte200']],
        ];
        foreach ($cutoffs[$kind] as [$limit, $code]) {
            if ($area < $limit) return $code;
        }
        return $cutoffs[$kind][count($cutoffs[$kind]) - 1][1];
    }
}
