<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SpadToolsRatesController extends Controller
{
    public function active(string $code)
    {
        $today = Carbon::today('Asia/Tehran')->toDateString();
        $rate = DB::table('spad_tools_rates')->where('code', $code)
            ->where('valid_from', '<=', $today)->where('valid_until', '>=', $today)
            ->orderByDesc('valid_from')->orderByDesc('id')
            ->first(['code', 'category', 'label', 'value', 'unit', 'source', 'valid_from', 'valid_until']);

        return response()->json(['data' => $rate])->header('Cache-Control', 'no-store');
    }

    public function index()
    {
        $this->adminId();

        return response()->json(['data' => DB::table('spad_tools_rates')->orderByDesc('id')->paginate(25)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $adminId = $this->adminId();
        $rate = $request->validate([
            'code' => 'required|string|max:64|regex:/^[a-z][a-z0-9-]*$/D',
            'category' => 'required|in:materials,steel,labor,design,supervision,tax,insurance,energy,services,regional,annual',
            'label' => 'required|string|max:120',
            'value' => 'required|regex:/^\d{1,12}(\.\d{1,6})?$/D',
            'unit' => 'required|string|max:80',
            'source' => 'required|string|max:250',
            'valid_from' => 'required|date_format:Y-m-d',
            'valid_until' => 'required|date_format:Y-m-d|after_or_equal:valid_from',
        ]);
        if ($rate['code'] === 'electricity-effective') {
            abort_unless($rate['category'] === 'energy' && $rate['unit'] === 'تومان/کیلووات‌ساعت', 422);
        }

        $id = DB::table('spad_tools_rates')->insertGetId($rate + ['admin_id' => $adminId, 'created_at' => now()]);

        return response()->json(['data' => ['id' => $id]], 201)->header('Cache-Control', 'private, no-store');
    }

    private function adminId(): int
    {
        $admin = auth('admin')->user();
        abort_unless($admin && $admin->roles()->where('name', 'Super Admin')->exists(), 403);

        return (int) $admin->getAuthIdentifier();
    }
}
