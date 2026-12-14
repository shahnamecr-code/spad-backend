<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Services\ApiIrClient;
use App\Services\NemudaPropertyMarket;
use App\Services\SpadSmsService;
use App\Services\ValuationActivity;
use App\Services\ValuationPricing;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SpadRegistrationValuationTest extends TestCase
{
    private const EXPORT = '/api/admin/site-usage/valuations/export';
    private const REPORT = '/api/admin/site-usage/valuations/search';
    private const POSTAL = '/api/property-valuation/postal-lookup';
    private const ESTIMATE = '/api/property-valuation/estimate';
    private const SMS = '/api/admin/settings/sms';
    private const SIGNUP = ['first_name' => 'کاربر', 'last_name' => 'آزمایشی', 'mobile' => '09120000001', 'password' => 'fixture-only'];
    private const INPUT = ['postal_code' => '1234567890', 'consent' => true, 'source' => 'valuation'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        foreach ([
            '2014_10_12_000000_create_users_table' => 'CreateUsersTable',
            '2026_11_02_230000_create_spad_crm_pro_tables' => 'CreateSpadCrmProTables',
            '2026_11_07_200000_create_spad_sms_centre' => 'CreateSpadSmsCentre',
            '2026_11_08_180000_switch_sms_to_iranpayamak' => 'SwitchSmsToIranpayamak',
            '2026_11_08_230000_add_spad_customer_sms_features' => 'AddSpadCustomerSmsFeatures',
            '2026_11_05_160000_create_spad_user_property_portfolio_tables' => 'CreateSpadUserPropertyPortfolioTables',
            '2026_11_08_140000_create_property_acceptance_requests' => 'CreatePropertyAcceptanceRequests',
            '2026_11_24_150000_add_deal_type_to_spad_property_acceptance' => 'AddDealTypeToSpadPropertyAcceptance',
            '2026_12_13_180000_create_spad_valuation_pricing' => 'CreateSpadValuationPricing',
            '2026_12_13_120000_create_spad_valuation_events' => 'CreateSpadValuationEvents',
        ] as $file => $class) {
            require_once database_path("migrations/{$file}.php");
            (new $class())->up();
        }
        Schema::table('users', function (Blueprint $t) { $t->softDeletes(); });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('guard_name');
        });
        Schema::create('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('model_id');
            $t->unsignedBigInteger('role_id');
            $t->string('model_type');
        });
    }

    private function admin(bool $super = true): void
    {
        $admin = new Admin();
        $admin->id = $super ? 101 : 102;
        if ($super) {
            DB::table('roles')->insert(['id' => 1, 'name' => 'Super Admin', 'guard_name' => 'admin']);
            DB::table('model_has_roles')->insert(['role_id' => 1, 'model_id' => 101, 'model_type' => Admin::class]);
        }
        Sanctum::actingAs($admin);
    }

    private function valuationContact(int $number, array $crm = [], array $event = [], array $user = []): int
    {
        $mobile = '0912' . str_pad((string) $number, 7, '0', STR_PAD_LEFT);
        $id = DB::table('users')->insertGetId($user + ['mobile' => $mobile] + self::SIGNUP);
        DB::table('spad_crm_contacts')->insert($crm + [
            'site_user_id' => $id, 'mobile' => $mobile, 'full_name' => 'CRM',
            'sms_consent' => true, 'consent_recorded_at' => now(),
        ]);
        DB::table(ValuationActivity::TABLE)->insert($event + [
            'user_id' => $id, 'mobile_hash' => ValuationActivity::fingerprint('mobile', $mobile),
            'created_at' => now(), 'source' => 'valuation', 'stage' => 'estimate',
            'property_kind' => 'apartment', 'from_cache' => false, 'status_code' => 200,
            'details_encrypted' => Crypt::encryptString('private-property-data'),
        ]);
        return $id;
    }

    public function test_export_is_super_admin_only_and_excludes_ineligible_or_changed_numbers(): void
    {
        $csv = ['format' => 'csv'];
        $this->postJson(self::EXPORT, $csv)->assertUnauthorized();
        Sanctum::actingAs(User::create(self::SIGNUP));
        $this->postJson(self::EXPORT, $csv)->assertForbidden();
        $this->admin(false);
        $this->postJson(self::EXPORT, $csv)->assertForbidden();
        $this->admin();
        $this->postJson(self::EXPORT, ['format' => 'json'])->assertUnprocessable();
        $this->valuationContact(2, ['sms_consent' => false]);
        $this->valuationContact(3, ['opted_out_at' => now()]);
        $this->valuationContact(4, ['consent_recorded_at' => null]);
        $this->valuationContact(5, ['deleted_at' => now()]);
        $this->valuationContact(6, [], ['mobile_hash' => ValuationActivity::fingerprint('mobile', '09120000000')]);
        $this->valuationContact(7, ['site_user_id' => 500]);
        $this->valuationContact(8, [], [], ['deleted_at' => now()]);
        $this->valuationContact(9, [], [], ['status' => 0]);
        $this->valuationContact(10, [], ['created_at' => now()->subDays(91)]);
        $this->valuationContact(11, ['mobile' => '0999'], [], ['mobile' => '0999']);
        $this->valuationContact(12);
        DB::table('spad_crm_contacts')->where('mobile', '09120000012')->delete();
        $this->postJson(self::EXPORT, $csv)->assertNoContent()->assertHeader('X-Contact-Count', '0');
        $this->assertDatabaseCount('spad_customer_sms_outbox', 0);
    }

    public function test_export_respects_report_filters_across_all_pages_without_duplicates(): void
    {
        $this->admin();
        $id = $this->valuationContact(1, ['site_user_id' => null], [], ['first_name' => '=1+2', 'last_name' => 'مثال, "الف"']);
        $repeat = (array) DB::table(ValuationActivity::TABLE)->first();
        unset($repeat['id']);
        DB::table(ValuationActivity::TABLE)->insert($repeat);
        for ($i = 2; $i <= 27; $i++) $this->valuationContact($i);
        $this->valuationContact(28, [], ['stage' => 'postal']);
        $this->valuationContact(29, [], ['source' => 'acceptance']);
        $this->valuationContact(30, [], ['property_kind' => 'house']);
        $this->valuationContact(31, [], ['status_code' => 422]);
        $this->valuationContact(32, [], ['created_at' => now()->subDays(2)]);
        $filters = ['format' => 'csv', 'source' => 'valuation', 'kind' => 'apartment', 'stage' => 'estimate',
            'status' => 'success', 'from' => today()->toDateString(), 'page' => 2];
        $res = $this->postJson(self::EXPORT, $filters)->assertOk()->assertDownload()
            ->assertHeader('X-Contact-Count', '27')->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $content = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $rows = explode("\n", trim(substr($content, 3)));
        $this->assertCount(28, $rows);
        $this->assertSame(['شماره همراه', 'نام', 'نام خانوادگی'], str_getcsv($rows[0]));
        $this->assertSame(['09120000001', "'=1+2", 'مثال, "الف"'], str_getcsv($rows[1]));
        $this->assertSame('09120000027', str_getcsv($rows[27])[0]);
        $this->assertStringNotContainsString('private-property-data', $content);
        $this->postJson(self::EXPORT, ['user_id' => $id] + $filters)->assertOk()->assertHeader('X-Contact-Count', '1');
        $this->postJson(self::EXPORT, ['q' => '۰۹۱۲۰۰۰۰۰۰۲'] + $filters)->assertOk()->assertHeader('X-Contact-Count', '1');
        $this->postJson(self::EXPORT, ['q' => '۰۹۱۲۰۰۰۰۰۰۲', 'user_id' => $id] + $filters)->assertNoContent();
        $this->assertDatabaseCount('spad_customer_sms_outbox', 0);
    }

    public function test_excel_export_preserves_phone_and_persian_names_as_literal_text(): void
    {
        $this->admin();
        $this->valuationContact(1, [], [], ['first_name' => 'علی & رضا', 'last_name' => '=1+2']);
        $res = $this->postJson(self::EXPORT, ['format' => 'xlsx'])->assertOk()->assertDownload()
            ->assertHeader('X-Contact-Count', '1')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tmpfile();
        try {
            fwrite($file, $res->streamedContent());
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open(stream_get_meta_data($file)['uri']));
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $this->assertStringNotContainsString('<f>', $xml);
            $sheet = simplexml_load_string($xml);
            $this->assertSame('inlineStr', (string) $sheet->sheetData->row[1]->c[0]['t']);
            $this->assertSame('09120000001', (string) $sheet->sheetData->row[1]->c[0]->is->t);
            $this->assertSame('علی & رضا', (string) $sheet->sheetData->row[1]->c[1]->is->t);
            $this->assertSame('=1+2', (string) $sheet->sheetData->row[1]->c[2]->is->t);
        } finally {
            fclose($file);
        }
    }

    private function configureSms(bool $manager = true, string $pattern = ''): void
    {
        DB::table('spad_sms_settings')->insert([
            'id' => 1, 'provider' => 'iranpayamak', 'enabled' => true,
            'sender' => '5000000', 'api_key_encrypted' => Crypt::encryptString('fixture-only'),
            'admin_notify_enabled' => $manager, 'admin_mobile' => '09990000002',
            'events_json' => json_encode(['admin_registration' => ['enabled' => true, 'pattern_code' => $pattern]]),
        ]);
    }

    public function test_signup_alert_is_independent_deduplicated_and_contains_only_the_account_id(): void
    {
        $this->configureSms();
        Http::fake(['*' => Http::response(['status' => 'success'], 201)]);
        $this->postJson('/api/register', self::SIGNUP)->assertOk()->assertJsonPath('status', true);
        $this->postJson('/api/register', self::SIGNUP)->assertUnprocessable();
        $this->assertFalse(app(SpadSmsService::class)->notifyNewRegistration(1));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['recipients'] === ['09990000002'] &&
            str_contains($r['text'], 'شناسه 1') && !str_contains($r['text'], self::SIGNUP['mobile']));
        $this->assertDatabaseHas('spad_sms_delivery_logs', ['event' => 'admin_registration', 'status' => 'sent']);
    }

    public function test_disabled_manager_and_test_messages_do_not_send_a_registration_alert(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success'])]);
        $this->configureSms(false);
        $this->postJson('/api/register', self::SIGNUP)->assertOk();
        Http::assertNothingSent();
        DB::table('spad_sms_settings')->update(['admin_notify_enabled' => true,
            'events_json' => json_encode(['registration' => ['enabled' => true]])]);
        $sms = app(SpadSmsService::class);
        $this->assertFalse($sms->notifyNewRegistration(2));
        $this->assertTrue($sms->notify('registration', '09120000001', [], 'test:1'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['recipients'] === ['09120000001']);
    }

    public function test_saved_admin_switch_and_pattern_work_and_rejection_does_not_break_signup(): void
    {
        Http::fake(['*' => Http::response(['status' => 'failed'], 502)]);
        $this->admin();
        $this->getJson(self::SMS)->assertOk()->assertJsonPath('data.events.admin_registration.enabled', false);
        $settings = ['sender' => '5000000', 'api_key' => 'fixture-only', 'daily_limit' => 100,
            'admin_notify_enabled' => true, 'enabled' => true,
            'events' => ['admin_registration' => ['enabled' => true, 'pattern_code' => 'new-user']]];
        $this->postJson(self::SMS, $settings)->assertUnprocessable();
        $this->postJson(self::SMS, $settings + ['admin_mobile' => '09990000002'])->assertOk();
        $this->getJson(self::SMS)->assertOk()->assertJsonPath('data.events.admin_registration.enabled', true);
        $this->postJson('/api/register', self::SIGNUP)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['recipient'] === '09990000002' && $r['code'] === 'new-user' &&
            (array) $r['attributes'] === ['id' => '1']);
        $this->assertDatabaseHas('spad_sms_delivery_logs', ['event' => 'admin_registration', 'status' => 'failed']);
    }

    public function test_only_super_admin_can_change_the_private_rate_and_stale_saves_are_rejected(): void
    {
        $url = '/api/admin/valuation-pricing';
        $setting = ['percent' => '5.25', 'revision' => 0];
        $this->getJson($url)->assertUnauthorized();
        $this->postJson($url, $setting)->assertUnauthorized();
        Sanctum::actingAs(User::create(self::SIGNUP));
        $this->getJson($url)->assertForbidden();
        $this->postJson($url, $setting)->assertForbidden();
        $this->admin(false);
        $this->getJson($url)->assertForbidden();
        $this->postJson($url, $setting)->assertForbidden();
        $this->admin();
        $this->getJson($url)->assertOk()->assertJsonPath('data.percent', 0);
        foreach (['-1', '1e2', '1.001', '1000', 'abc', '', null, [5]] as $bad) {
            $this->postJson($url, ['percent' => $bad, 'revision' => 0])->assertUnprocessable();
        }
        $this->postJson($url, $setting)->assertOk()->assertJsonPath('data.percent', 5.25)
            ->assertJsonPath('data.revision', 1);
        $this->postJson($url, ['percent' => '0', 'revision' => 0])->assertStatus(409);
        $this->assertDatabaseHas('spad_valuation_pricing', ['increase_bps' => 525, 'updated_by' => 101]);
        $this->assertStringContainsString('no-store', $this->getJson($url)->headers->get('Cache-Control'));
        $this->postJson($url, ['percent' => '0', 'revision' => 1])->assertOk()->assertJsonPath('data.percent', 0);
    }

    public function test_sale_quote_uses_the_minimum_and_applies_the_rate_once_across_estimates_portfolio_and_acceptance(): void
    {
        $this->admin();
        $admin = auth()->user();
        $url = '/api/admin/valuation-pricing';
        $this->postJson($url, ['percent' => '5', 'revision' => 0])->assertOk();
        $user = User::create(self::SIGNUP);
        Sanctum::actingAs($user);
        $this->mock(ApiIrClient::class)->shouldReceive('execute')->once()->andReturn([
            'province' => 'فارس', 'city' => 'شیراز', 'district' => 'معالی‌آباد',
        ]);
        $market = $this->mock(NemudaPropertyMarket::class);
        $market->shouldReceive('matchCity')->andReturn(['id' => 4, 'name' => 'شیراز']);
        $market->shouldReceive('children')->andReturn(['places' => [['id' => 7, 'name' => 'معالی‌آباد', 'price_per_m2' => 20000000]]]);
        $market->shouldReceive('place')->andReturn([]);
        $market->shouldReceive('priceDetails')->andReturn(['price_per_m2' => 20000000, 'range_low' => 15000000,
            'range_high' => 27000000, 'data_points' => 8, 'coverage' => 'solid', 'computed_at' => null, 'window_days' => 30]);
        $market->shouldReceive('urlForPlace')->andReturn('https://nemuda.com/7');
        $lookup = $this->postJson(self::POSTAL, self::INPUT)->assertOk()->json('data');
        $this->assertSame([['id' => 7, 'name' => 'معالی‌آباد']], $lookup['neighborhoods']);
        $input = ['lookup_token' => $lookup['lookup_token'], 'property_kind' => 'apartment',
            'area_m2' => 90, 'place_id' => 7, 'range_low' => 1, 'range_high' => 3, 'percent' => '99', 'estimated_total_toman' => 1];
        // The 15M lower bound is the base for the 90 m² estimate, with the 5% rate applied once.
        $result = $this->postJson(self::ESTIMATE, $input + ['source' => 'valuation'])->assertOk()->assertJsonPath('data.estimated_total_toman', 1417500000);
        foreach (['percent', 'increase_bps', 'price_per_m2_toman', 'range_low_toman', 'range_high_toman', 'base_price'] as $key) {
            $this->assertArrayNotHasKey($key, $result->json('data'));
        }
        $receipt = ['quote_token' => $result->json('data.quote_token')];
        $asset = $this->postJson('/api/my-property-assets', $receipt)->assertCreated()
            ->assertJsonPath('data.estimated_total_toman', 1417500000)->json('data');
        $this->assertSame(15750000, $asset['price_per_m2_toman']);
        $this->assertArrayNotHasKey('range_low_toman', $asset);
        $refresh = '/api/my-property-assets/' . $asset['id'] . '/refresh';
        $this->postJson($refresh)->assertOk()->assertJsonPath('data.estimated_total_toman', 1417500000);
        Sanctum::actingAs($admin);
        $this->postJson(self::REPORT, ['stage' => 'estimate'])->assertOk()
            ->assertJsonPath('data.items.0.details.result.estimated_total_toman', 1417500000)
            ->assertJsonPath('data.items.0.details.result.price_per_m2_toman', 15750000)
            ->assertJsonPath('data.items.0.details.result.range_low_toman', 1417500000)
            ->assertJsonPath('data.items.0.details.result.range_high_toman', 2551500000);
        $this->postJson($url, ['percent' => '2.5', 'revision' => 1])->assertOk();
        Sanctum::actingAs($user);
        $this->postJson(self::ESTIMATE, $input + ['source' => 'acceptance'])->assertOk()
            ->assertJsonPath('data.estimated_total_toman', 1383750000);
        $this->postJson($refresh)->assertOk()->assertJsonPath('data.estimated_total_toman', 1383750000);
        $this->postJson('/api/property-acceptance/submit', $receipt + ['owner_confirmed' => true, 'contact_consent' => true])
            ->assertCreated();
        $this->assertDatabaseHas('spad_property_acceptance_requests', ['estimated_total_toman' => 1417500000]);
        Sanctum::actingAs($admin);
        $this->postJson($url, ['percent' => 0, 'revision' => 2])->assertOk();
        Sanctum::actingAs($user);
        $this->postJson(self::ESTIMATE, $input)->assertOk()->assertJsonPath('data.estimated_total_toman', 1350000000);
    }

    public function test_sale_quote_uses_the_unrounded_minimum_even_without_an_upper_bound(): void
    {
        $base = ['price_per_m2' => 19000000];
        $quote = ValuationPricing::quote($base + ['range_low' => 15000000.4, 'range_high' => 25000001], 90);
        $this->assertSame(15000000, $quote['price_per_m2_toman']);
        $this->assertSame(1350000036, $quote['estimated_total_toman']);
        $this->assertSame(1350000036, $quote['range_low_toman']);
        $this->assertSame(2250000090, $quote['range_high_toman']);

        foreach ([[], ['range_high' => null], ['range_high' => 'unknown'], ['range_high' => INF]] as $extra) {
            $onlyLow = ValuationPricing::quote($base + ['range_low' => 15000000.4] + $extra, 90);
            $this->assertSame(1350000036, $onlyLow['estimated_total_toman']);
            $this->assertNull($onlyLow['range_high_toman']);
        }

        $equal = ValuationPricing::quote($base + ['range_low' => 17000000, 'range_high' => 17000000], 90);
        $this->assertSame(1530000000, $equal['estimated_total_toman']);
    }

    public function test_sale_quote_uses_the_reference_price_for_missing_or_invalid_minimum(): void
    {
        $base = ['price_per_m2' => 20000000];
        foreach ([
            [], ['range_low' => null], ['range_high' => 27000000],
            ['range_low' => 21000000, 'range_high' => 27000000],
            ['range_low' => 'unknown'], ['range_low' => INF],
            ['range_low' => 0, 'range_high' => 27000000],
            ['range_low' => -10, 'range_high' => 27000000],
            ['range_low' => 15000000, 'range_high' => 12000000],
        ] as $bounds) {
            $quote = ValuationPricing::quote($base + $bounds, 90);
            $this->assertSame(1800000000, $quote['estimated_total_toman']);
            $this->assertSame(20000000, $quote['price_per_m2_toman']);
            $this->assertNull($quote['range_low_toman']);
        }
    }

    public function test_valuation_history_preserves_original_number_and_verified_property_only(): void
    {
        $this->postJson(self::REPORT)->assertUnauthorized();
        $this->postJson(self::POSTAL, self::INPUT)->assertUnauthorized();
        $user = User::create(self::SIGNUP);
        Sanctum::actingAs($user);
        $this->postJson(self::REPORT)->assertForbidden();
        $this->mock(ApiIrClient::class)->shouldReceive('execute')->once()->andReturn([
            'province' => 'فارس', 'city' => 'شیراز', 'district' => 'معالی‌آباد', 'address' => 'secret street', 'lat' => 29, 'long' => 52,
        ]);
        $market = $this->mock(NemudaPropertyMarket::class);
        $market->shouldReceive('matchCity')->andReturn(['id' => 4, 'name' => 'شیراز']);
        $market->shouldReceive('children')->andReturn(['places' => [['id' => 7, 'name' => 'معالی‌آباد']]]);
        $market->shouldReceive('place')->once()->andReturn([]);
        $market->shouldReceive('priceDetails')->andReturn(['price_per_m2' => 20000000, 'range_low' => null,
            'range_high' => null, 'data_points' => 8, 'coverage' => 'solid', 'computed_at' => null, 'window_days' => 30]);
        $market->shouldReceive('urlForPlace')->andReturn('https://example.test/7');
        $token = $this->postJson(self::POSTAL, self::INPUT + ['user_id' => 70])->assertOk()->json('data.lookup_token');
        $this->postJson(self::POSTAL, self::INPUT)->assertOk()->assertJsonPath('data.lookup_token', $token);
        $body = ['lookup_token' => $token, 'source' => 'valuation', 'place_id' => 7, 'area_m2' => 90,
            'property_kind' => 'apartment', 'rooms' => '2', 'parking' => 'yes', 'estimated_total_toman' => 1];
        $quote = $this->postJson(self::ESTIMATE, $body)->assertOk()->json('data.quote_token');
        $this->assertNotEmpty($quote);
        $this->assertDatabaseCount(ValuationActivity::TABLE, 3);
        $raw = DB::table(ValuationActivity::TABLE)->get()->toJson();
        foreach ([$token, $quote, 'secret street', '1234567890', '09120000001'] as $s) $this->assertStringNotContainsString($s, $raw);
        $user->update(['mobile' => '09120000003']);
        $this->admin(false);
        $this->postJson(self::REPORT)->assertForbidden();
        $this->admin();
        $report = $this->postJson(self::REPORT, ['q' => '۰۹۱۲۰۰۰۰۰۰۱'])->assertOk()
            ->assertJsonPath('data.summary.total', 3)->assertJsonPath('data.summary.users', 1)
            ->assertJsonPath('data.summary.postal', 2)->assertJsonPath('data.summary.priced', 1)
            ->assertJsonPath('data.items.0.user_id', $user->id)->assertJsonPath('data.items.1.cached', true)
            ->assertJsonPath('data.items.0.details.postal_code', '1234567890')
            ->assertJsonPath('data.items.0.details.result.place_name', 'معالی‌آباد')
            ->assertJsonPath('data.items.0.details.result.estimated_total_toman', 1800000000)
            ->assertJsonPath('data.items.0.details.property.parking', 'yes');
        $this->assertStringContainsString('no-store', $report->headers->get('Cache-Control'));
        foreach ([$token, $quote, 'secret street', 'mobile_hash', 'postal_hash', 'details_encrypted'] as $s) {
            $this->assertStringNotContainsString($s, $report->getContent());
        }
        foreach ([['q' => '۱۲۳۴۵۶۷۸۹۰', 'kind' => 'apartment'], ['q' => 'کاربر آزمایشی', 'stage' => 'estimate'],
            ['status' => 'cached'], ['source' => 'valuation', 'from' => today()->toDateString(), 'stage' => 'estimate']] as $filter) {
            $this->postJson(self::REPORT, $filter)->assertOk()->assertJsonPath('data.summary.total', 1);
        }
        $this->postJson(self::REPORT, ['source' => 'acceptance'])->assertOk()->assertJsonPath('data.summary.total', 0);
        $this->postJson(self::REPORT, ['from' => '2026-03-05', 'to' => '2026-03-04'])->assertUnprocessable();
    }

    public function test_failed_lookup_and_expired_receipt_do_not_disclose_other_accounts_or_provider_data(): void
    {
        Sanctum::actingAs(User::create(self::SIGNUP));
        $this->mock(ApiIrClient::class)->shouldReceive('execute')->once()->andThrow(new \RuntimeException('provider-error', 503));
        $this->postJson(self::POSTAL, array_replace(self::INPUT, ['source' => 'acceptance']))->assertStatus(503);
        $this->postJson(self::POSTAL, array_replace(self::INPUT, ['consent' => false]))->assertUnprocessable();
        $token = str_repeat('x', 48);
        cache()->put('spad:valuation:receipt:' . $token, ['user_id' => 9, 'postal_code' => '0987654321']);
        $this->postJson(self::ESTIMATE, ['lookup_token' => $token, 'area_m2' => 85, 'property_kind' => 'house'])->assertStatus(410);
        $this->admin();
        $report = $this->postJson(self::REPORT, ['status' => 'failed'])->assertOk()
            ->assertJsonPath('data.summary.failed', 2)->assertJsonPath('data.items.0.details.postal_code', null)
            ->assertJsonPath('data.items.1.source', 'acceptance')->assertJsonPath('data.items.0.source', 'unknown');
        $this->assertStringNotContainsString('provider-error', $report->getContent());
        $this->assertStringNotContainsString('0987654321', $report->getContent());
        DB::table(ValuationActivity::TABLE)->where('id', 1)->update(['created_at' => now()->subDays(91)]);
        $this->postJson(self::REPORT)->assertJsonPath('data.summary.total', 1);
        ValuationActivity::prune();
        $this->assertDatabaseCount(ValuationActivity::TABLE, 1);
    }
}
