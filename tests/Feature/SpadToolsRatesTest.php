<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpadToolsRatesTest extends TestCase
{
    private const PUBLIC_RATE = '/api/spad-tools/rates/electricity-effective';
    private const ADMIN_RATES = '/api/admin/spad-tools-rates';

    public function test_only_super_admin_can_publish_rates_and_public_lookup_uses_valid_versions(): void
    {
        require_once database_path('migrations/2026_11_30_140000_create_spad_tools_rates.php');
        (new \CreateSpadToolsRates())->up();
        require_once database_path('migrations/2021_06_30_113127_create_permission_tables.php');
        (new \CreatePermissionTables())->up();
        $this->travelTo(Carbon::parse('2026-11-30 00:10:00', 'Asia/Tehran'));

        $rate = [
            'code' => 'electricity-effective', 'category' => 'energy', 'label' => 'نرخ نمونه',
            'unit' => 'تومان/کیلووات‌ساعت', 'source' => 'منبع آزمایشی', 'value' => '10.25',
            'valid_from' => '2026-11-30', 'valid_until' => '2026-11-30',
        ];
        $this->getJson(self::PUBLIC_RATE)->assertExactJson(['data' => null]);
        $this->postJson(self::ADMIN_RATES, $rate)->assertUnauthorized();

        $admin = new Admin();
        $admin->id = 55;
        $this->actingAs($admin, 'admin');
        Sanctum::actingAs($admin);
        $this->postJson(self::ADMIN_RATES, $rate)->assertForbidden();
        $roleId = DB::table('roles')->insertGetId(['name' => 'Super Admin', 'title' => 'Super Admin', 'guard_name' => 'admin']);
        $admin->roles()->attach($roleId);
        $this->postJson(self::ADMIN_RATES, array_replace($rate, ['unit' => 'ریال']))->assertUnprocessable();
        $this->postJson(self::ADMIN_RATES, $rate)->assertCreated();
        $this->postJson(self::ADMIN_RATES, array_replace($rate, ['value' => '12.50']))->assertCreated();
        $this->postJson(self::ADMIN_RATES, array_replace($rate, [
            'valid_from' => '2026-12-01', 'valid_until' => '2026-12-01', 'value' => '99',
        ]))->assertCreated();
        $this->getJson(self::ADMIN_RATES)->assertOk()->assertJsonPath('data.total', 3);
        $public = $this->getJson(self::PUBLIC_RATE)->assertOk()->assertJsonPath('data.source', $rate['source']);
        $this->assertEquals(12.50, $public->json('data.value'));
        $this->travel(2)->days();
        $this->getJson(self::PUBLIC_RATE)->assertExactJson(['data' => null]);
    }
}
