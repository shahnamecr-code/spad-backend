<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Advertisement;
use App\Models\User;
use App\Services\PublicSitePages;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PublicSiteUserDirectoryController extends Controller
{
    private const VIEWS = 'spad_public_site_page_views';
    private const PRESENCE_MINUTES = 5;
    private const ORDERS = [
        'raffle_orders' => 'سفارش قرعه‌کشی',
        'property_deposit_orders' => 'سفارش بیعانهٔ ملک',
    ];
    private const ACTIONS = PublicSiteUserStatsController::ACTIVITIES + [
        'users' => 'ایجاد حساب اسپاد',
        'meetings' => 'ثبت درخواست بازدید حضوری',
        'advertisements' => 'ثبت آگهی ملک',
    ] + self::ORDERS;
    private const USER_COLUMNS = [
        'id', 'first_name', 'last_name', 'mobile', 'email', 'status', 'created_at',
        'updated_at', 'deleted_at', 'phone_verified_at', 'email_verified_at',
        'public_last_login_at', 'public_last_seen_at',
    ];

    public function overview(Request $request)
    {
        $this->authorizeSuperAdmin($request);
        $now = now('Asia/Tehran');
        $key = 'spad:public-user-overview:v1:' . $now->toDateString();

        return $this->report(Cache::remember($key, 30, function () use ($now) {
            $today = $now->copy()->startOfDay();
            $start = $today->copy()->subDays(6);
            $registrations = User::withTrashed()->whereBetween('created_at', [$start, $now])
                ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')->groupByRaw('DATE(created_at)')
                ->pluck('total', 'day');

            $hasViews = Schema::hasTable(self::VIEWS);
            $views = $hasViews ? DB::table(self::VIEWS) : null;
            $activity = $hasViews ? (clone $views)->whereBetween('created_at', [$start, $now])
                ->selectRaw('DATE(created_at) AS day, COUNT(DISTINCT user_id) AS accounts, COUNT(*) AS total, COUNT(property_id) AS properties')
                ->groupByRaw('DATE(created_at)')->get()->keyBy('day') : collect();
            $firstTrackedDay = $hasViews
                ? substr((string) ((clone $views)->min('created_at') ?? $today->toDateString()), 0, 10) : null;

            $days = [];
            for ($day = $start->copy(); $day <= $today; $day->addDay()) {
                $date = $day->toDateString();
                $row = $activity->get($date);
                $days[] = [
                    'day' => $date,
                    'registrations' => (int) $registrations->get($date, 0),
                    'active_accounts' => $firstTrackedDay !== null && $date >= $firstTrackedDay ? (int) ($row->accounts ?? 0) : null,
                ];
            }

            $row = $activity->get($today->toDateString());
            return [
                'generated_at' => $now->toIso8601String(),
                'presence_minutes' => self::PRESENCE_MINUTES,
                'summary' => [
                    'registrations' => (int) $registrations->get($today->toDateString(), 0),
                    'online' => User::query()->where('public_last_seen_at', '>=', $now->copy()->subMinutes(self::PRESENCE_MINUTES))->count(),
                    'active_accounts' => $hasViews ? (int) ($row->accounts ?? 0) : null,
                    'page_views' => $hasViews ? (int) ($row->total ?? 0) - (int) ($row->properties ?? 0) : null,
                    'property_views' => $hasViews ? (int) ($row->properties ?? 0) : null,
                ],
                'days' => $days,
            ];
        }));
    }

    public function index(Request $request)
    {
        $this->authorizeSuperAdmin($request);
        $filters = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'q' => 'nullable|string|max:100',
            'registered' => 'sometimes|in:all,today,week,month',
            'status' => 'sometimes|in:all,active,inactive,archived',
            'sort' => 'sometimes|in:newest,oldest',
            'presence' => 'sometimes|in:all,online',
        ]);

        $today = now('Asia/Tehran')->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $hasViews = Schema::hasTable(self::VIEWS);
        $accounts = User::withTrashed();
        $query = (clone $accounts)->select(self::USER_COLUMNS);
        $term = trim(strtr($filters['q'] ?? '', [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]));
        if ($term !== '') {
            foreach (preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $like = '%' . strtr($word, ['!' => '!!', '_' => '!_', '%' => '!%']) . '%';
                $query->where(function ($match) use ($word, $like) {
                    foreach (['first_name', 'last_name', 'email', 'mobile'] as $column) {
                        $match->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$like]);
                    }
                    if (ctype_digit($word) && strlen($word) <= 16) {
                        $match->orWhere('id', $word);
                    }
                });
            }
        }

        $days = ['today' => 0, 'week' => 6, 'month' => 29][$filters['registered'] ?? 'all'] ?? null;
        if ($days !== null) {
            $query->where('created_at', '>=', $today->copy()->subDays($days))->where('created_at', '<', $tomorrow);
        }

        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->whereNotNull('deleted_at');
        } elseif ($status !== 'all') {
            $query->whereNull('deleted_at')->where('status', $status === 'active' ? User::APPROVED : User::REJECTED);
        }

        if (($filters['presence'] ?? 'all') === 'online') {
            $query->whereNull('deleted_at')->where('public_last_seen_at', '>=', now('Asia/Tehran')->subMinutes(self::PRESENCE_MINUTES));
        }

        if ($hasViews) {
            $query->addSelect(['last_view_at' => DB::table(self::VIEWS)->select('created_at')
                ->whereColumn('user_id', 'users.id')->orderByDesc('created_at')->limit(1)]);
        }
        $direction = ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        $users = $query->orderBy('created_at', $direction)->orderBy('id', $direction)->paginate(25);

        return $this->report([
            'summary' => [
                'accounts' => $accounts->count(),
                'new_accounts' => (clone $accounts)->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)->count(),
                'visitors' => Schema::hasTable('spad_public_site_visitors')
                    ? DB::table('spad_public_site_visitors')->where('visit_day', $today->toDateString())->count()
                    : null,
                'signed_in_visitors' => $hasViews ? DB::table(self::VIEWS)->where('created_at', '>=', $today)
                    ->where('created_at', '<', $tomorrow)->distinct()->count('user_id') : null,
            ],
            'users' => $users->getCollection()->map(fn (User $user) => $this->account($user)),
            'page' => $users->currentPage(),
            'pages' => $users->lastPage(),
            'total' => $users->total(),
        ]);
    }

    public function show(Request $request, string $userId)
    {
        $this->authorizeSuperAdmin($request);
        abort_if(strlen($userId) > 20, 404);
        $filters = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'kind' => 'sometimes|in:all,page,property,operation,inquiry,order',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', $request->filled('from') ? 'after_or_equal:from' : 'sometimes'],
        ]);

        $user = User::withTrashed()->findOrFail($userId, self::USER_COLUMNS);
        $hasViews = Schema::hasTable(self::VIEWS);
        $views = $hasViews ? DB::table(self::VIEWS)->where('user_id', $user->id) : null;
        $totals = $views ? (clone $views)->selectRaw(
            'COUNT(*) AS views, COUNT(property_id) AS property_views, COUNT(DISTINCT property_id) AS properties, MAX(created_at) AS last_view_at'
        )->first() : null;
        $user->last_view_at = $totals->last_view_at ?? null;

        $kind = $filters['kind'] ?? 'all';
        $from = isset($filters['from']) ? Carbon::parse($filters['from'], 'Asia/Tehran')->startOfDay() : null;
        $until = isset($filters['to']) ? Carbon::parse($filters['to'], 'Asia/Tehran')->startOfDay()->addDay() : null;
        $restrictDates = static function ($query) use ($from, $until) {
            return $query->whereNotNull('created_at')
                ->when($from, fn ($builder) => $builder->where('created_at', '>=', $from))
                ->when($until, fn ($builder) => $builder->where('created_at', '<', $until));
        };

        $timeline = null;
        if ($views && in_array($kind, ['all', 'page', 'property'], true)) {
            $timeline = $restrictDates($views)->select('id', 'created_at', 'page', 'property_id')
                ->selectRaw("'view' AS source");
            if ($kind === 'page') {
                $timeline->whereNull('property_id');
            } elseif ($kind === 'property') {
                $timeline->whereNotNull('property_id');
            }
        }
        $sources = [
            'all' => array_keys(self::ACTIONS),
            'operation' => array_keys(self::ACTIONS),
            'inquiry' => ['inquiry_requests'],
            'order' => array_keys(self::ORDERS),
        ];
        foreach ($sources[$kind] ?? [] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $records = DB::table($table);
            if ($table === 'advertisements') {
                $records->where('writable_type', $user->getMorphClass())->where('writable_id', $user->id);
            } else {
                $records->where($table === 'users' ? 'id' : 'user_id', $user->id);
            }
            $operation = $restrictDates($records)
                ->select('id', 'created_at')->selectRaw('NULL AS page, NULL AS property_id, ? AS source', [$table]);
            $timeline = $timeline ? $timeline->unionAll($operation) : $operation;
        }

        $activity = $timeline ? DB::query()->fromSub($timeline, 'activity')
            ->orderByDesc('created_at')->orderBy('source')->orderByDesc('id')->paginate(30) : null;
        $events = $activity ? $activity->getCollection() : collect();
        $details = $this->operationDetails($events, $user);
        $propertyIds = $events->pluck('property_id')->merge(collect($details)->pluck('property_id'))
            ->filter()->unique()->values();
        $properties = $propertyIds->isEmpty() ? collect() : Advertisement::query()
            ->whereKey($propertyIds->all())->with(['properties' => fn ($query) => $query->where('property_slug', 'title')])
            ->get(['id', 'status'])->keyBy('id');

        return $this->report([
            'user' => $this->account($user),
            'page_tracking_available' => $hasViews,
            'totals' => [
                'page_views' => $totals ? (int) $totals->views - (int) $totals->property_views : null,
                'property_views' => $totals ? (int) $totals->property_views : null,
                'properties' => $totals ? (int) $totals->properties : null,
            ],
            'events' => $events->map(static function ($event) use ($properties, $details) {
                $eventId = $event->source . ':' . $event->id;
                $operation = $details[$eventId] ?? null;
                $propertyId = $event->property_id ?? ($operation['property_id'] ?? null);
                $property = $properties->get($propertyId);
                $title = $property ? $property->properties->first() : null;
                return [
                    'id' => $eventId,
                    'kind' => $event->source === 'view' ? ($propertyId ? 'property' : 'page') : 'operation',
                    'label' => $event->source === 'view' ? (PublicSitePages::LABELS[$event->page] ?? $event->page) : self::ACTIONS[$event->source],
                    'at' => Carbon::parse($event->created_at, 'Asia/Tehran')->toIso8601String(),
                    'page' => $event->page,
                    'property_id' => $propertyId,
                    'operation' => $operation,
                    'property_title' => $title ? ($title->text_value ?: $title->textarea_value) : null,
                    'property_url' => $property && (int) $property->status === Advertisement::APPROVED ? '/property/' . $property->id : null,
                ];
            }),
            'page' => $activity ? $activity->currentPage() : 1,
            'pages' => $activity ? $activity->lastPage() : 1,
            'total' => $activity ? $activity->total() : 0,
        ]);
    }

    private function operationDetails($events, User $user): array
    {
        $details = [];
        foreach ($events->groupBy('source') as $source => $rows) {
            if ($source === 'inquiry_requests') {
                $requests = \App\Models\InquiryRequest::query()->where('user_id', $user->id)
                    ->whereKey($rows->pluck('id')->all())->with('service:id,title')
                    ->get(['id', 'inquiry_service_id', 'reference', 'status', 'payment_status', 'amount', 'input_data']);
                foreach ($requests as $item) {
                    $inputs = $item->input_data ?? [];
                    $property = filter_var($inputs['advertisement_id'] ?? $inputs['property_id'] ?? null, FILTER_VALIDATE_INT);
                    $postalCode = $inputs['postalCode'] ?? $inputs['postal_code'] ?? null;
                    $details[$source . ':' . $item->id] = [
                        'inquiry_id' => $item->id,
                        'property_reference' => is_scalar($postalCode) && preg_match('/^[0-9۰-۹٠-٩]{10}$/u', (string) $postalCode) ? (string) $postalCode : null,
                        'title' => optional($item->service)->title, 'reference' => $item->reference,
                        'status' => $item->status, 'payment_status' => $item->payment_status,
                        'amount' => (int) $item->amount, 'property_id' => $property > 0 ? $property : null,
                    ];
                }
            } elseif (isset(self::ORDERS[$source])) {
                $orders = DB::table($source)->where($source . '.user_id', $user->id)
                    ->whereIn($source . '.id', $rows->pluck('id'))
                    ->select($source . '.id', $source . '.tracking_code', $source . '.status', $source . '.amount');
                if ($source === 'raffle_orders') {
                    $orders->leftJoin('property_raffles', 'property_raffles.id', '=', 'raffle_orders.raffle_id')
                        ->addSelect('property_raffles.advertisement_id');
                } else {
                    $orders->addSelect('property_deposit_orders.advertisement_id');
                }
                foreach ($orders->get() as $item) {
                    $details[$source . ':' . $item->id] = [
                        'reference' => $item->tracking_code, 'status' => $item->status,
                        'amount' => (int) $item->amount, 'property_id' => $item->advertisement_id,
                    ];
                }
            }
        }

        return $details;
    }

    private function authorizeSuperAdmin(Request $request): void
    {
        $admin = $request->user() instanceof Admin ? $request->user() : auth('admin')->user();
        abort_unless($admin instanceof Admin && $admin->hasRole('Super Admin'), 403);
    }

    private function account(User $user): array
    {
        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'name' => trim($user->full_name),
            'mobile' => $user->mobile,
            'email' => $user->email,
            'status' => $user->trashed() ? 'archived' : ((int) $user->status === User::APPROVED ? 'active' : 'inactive'),
            'registered_at' => optional($user->created_at)->toIso8601String(),
            'updated_at' => optional($user->updated_at)->toIso8601String(),
            'archived_at' => optional($user->deleted_at)->toIso8601String(),
            'email_verified_at' => optional($user->email_verified_at)->toIso8601String(),
            'phone_verified_at' => $this->timestamp($user->phone_verified_at),
            'last_view_at' => $this->timestamp($user->last_view_at),
            'last_login_at' => $this->timestamp($user->public_last_login_at),
            'last_seen_at' => $this->timestamp($user->public_last_seen_at),
            'online' => !$user->trashed() && $user->public_last_seen_at
                && Carbon::parse($user->public_last_seen_at, 'Asia/Tehran')->gte(now('Asia/Tehran')->subMinutes(self::PRESENCE_MINUTES)),
        ];
    }

    private function timestamp($value): ?string
    {
        return $value ? Carbon::parse($value, 'Asia/Tehran')->toIso8601String() : null;
    }

    private function report(array $data)
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
