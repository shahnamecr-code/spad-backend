<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\ValuationPricing;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ValuationPricingController extends Controller
{
    public function __invoke(Request $request)
    {
        $admin = $request->user();
        abort_unless($admin instanceof Admin && $admin->hasRole('Super Admin'), 403);

        if ($request->isMethod('post')) {
            $data = $request->validate([
                'percent' => ['required', 'numeric', 'regex:/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/D'],
                'revision' => 'required|integer|min:0',
            ]);
            $updated = DB::table(ValuationPricing::TABLE)->where('id', 1)
                ->where('revision', $data['revision'])->update([
                    'increase_bps' => (int) round((float) $data['percent'] * 100),
                    'revision' => (int) $data['revision'] + 1,
                    'updated_by' => $admin->getKey(),
                    'updated_at' => now(),
                ]);
            abort_unless($updated, 409, 'تنظیمات تغییر کرده است. مقدار فعلی را دوباره دریافت کنید.');
        }

        $rate = ValuationPricing::current();
        return response()->json(['data' => [
            'percent' => (int) $rate->increase_bps / 100,
            'revision' => (int) $rate->revision,
            'updated_at' => $rate->updated_at ? Carbon::parse($rate->updated_at)->toIso8601String() : null,
        ]])->header('Cache-Control', 'private, no-store');
    }
}
