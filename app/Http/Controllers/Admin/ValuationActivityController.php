<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\ValuationActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class ValuationActivityController extends Controller
{
    public function __invoke(Request $request)
    {
        $admin = $request->user();
        abort_unless($admin instanceof Admin && $admin->hasRole('Super Admin'), 403);
        $filters = $request->validate([
            'page' => 'sometimes|integer|min:1|max:1000000',
            'user_id' => 'nullable|integer|min:1',
            'q' => 'nullable|string|max:80',
            'stage' => 'nullable|in:postal,estimate',
            'source' => 'nullable|in:valuation,acceptance,unknown',
            'status' => 'nullable|in:success,failed,cached',
            'kind' => 'nullable|in:apartment,house,land,shop,office',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', $request->filled('from') ? 'after_or_equal:from' : 'sometimes'],
        ]);
        $query = DB::table(ValuationActivity::TABLE . ' as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.created_at', '>=', now()->subDays(ValuationActivity::DAYS));
        foreach (['source' => 'source', 'stage' => 'stage', 'kind' => 'property_kind', 'user_id' => 'user_id'] as $key => $column) {
            if (isset($filters[$key])) $query->where('e.' . $column, $filters[$key]);
        }
        if (isset($filters['from'])) $query->where('e.created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        if (isset($filters['to'])) $query->where('e.created_at', '<', Carbon::parse($filters['to'])->startOfDay()->addDay());
        switch ($filters['status'] ?? '') {
            case 'cached': $query->where('e.from_cache', true); break;
            case 'failed': $query->where('e.status_code', '>=', 400); break;
            case 'success': $query->where('e.status_code', 200); break;
        }
        $term = trim(strtr($filters['q'] ?? '', array_combine(
            preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')
        )));
        if ($term !== '') {
            $digits = preg_replace('/[\s-]/u', '', $term);
            if (preg_match('/^(?:\+98|98|0)9\d{9}$/D', $digits)) {
                $query->where('e.mobile_hash', ValuationActivity::fingerprint('mobile', '0' . substr($digits, -10)));
            } elseif (preg_match('/^\d{10}$/D', $digits)) {
                $query->where('e.postal_hash', ValuationActivity::fingerprint('postal', $digits));
            } else {
                foreach (preg_split('/\s+/u', $term, 5) as $word) {
                    $like = '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                    $query->where(function ($names) use ($like) {
                        $names->whereRaw("u.first_name LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("u.last_name LIKE ? ESCAPE '!'", [$like]);
                    });
                }
            }
        }

        $summary = (clone $query)->selectRaw("COUNT(*) AS total, COUNT(DISTINCT e.user_id) AS users,
            COUNT(CASE WHEN e.stage = 'postal' THEN 1 END) AS postal,
            COUNT(CASE WHEN e.stage = 'estimate' AND e.status_code = 200 THEN 1 END) AS priced,
            COUNT(CASE WHEN e.status_code >= 400 THEN 1 END) AS failed")->first();
        $page = (int) ($filters['page'] ?? 1);
        $size = 25;
        $rows = $query->select('e.*', 'u.first_name', 'u.last_name')->orderByDesc('e.created_at')
            ->orderByDesc('e.id')->forPage($page, $size)->get();
        return response()->json(['data' => [
            'summary' => array_map('intval', (array) $summary),
            'items' => $rows->map(function ($event) {
                try {
                    $details = json_decode(Crypt::decryptString($event->details_encrypted), true, 16, JSON_THROW_ON_ERROR);
                } catch (\Illuminate\Contracts\Encryption\DecryptException | \JsonException $e) {
                    $details = null;
                }
                return [
                    'id' => $event->id, 'user_id' => $event->user_id,
                    'name' => trim($event->first_name . ' ' . $event->last_name),
                    'at' => Carbon::parse($event->created_at)->toIso8601String(),
                    'source' => $event->source, 'stage' => $event->stage,
                    'status_code' => (int) $event->status_code, 'cached' => (bool) $event->from_cache,
                    'kind' => $event->property_kind, 'details' => $details,
                ];
            }),
            'page' => $page, 'pages' => max(1, (int) ceil($summary->total / $size)),
            'retention_days' => ValuationActivity::DAYS,
        ]])->header('Cache-Control', 'private, no-store');
    }
}
