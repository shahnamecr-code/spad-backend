<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SpadAiAssistantSetting;
use App\Models\User;
use App\Services\SpadToolAiCatalog;
use App\Services\SpadToolsApiSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpadToolsAiTest extends TestCase
{
    private const ROOT = '/api/spad-tools/ai/';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aEioAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('A', 32))]);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('mobile')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        require_once database_path('migrations/2026_11_03_001000_create_spad_ai_assistant_settings.php');
        (new \CreateSpadAiAssistantSettings())->up();
        require_once database_path('migrations/2026_11_30_120000_create_spad_tools_api_settings.php');
        (new \CreateSpadToolsApiSettings())->up();
        require_once database_path('migrations/2021_06_30_113127_create_permission_tables.php');
        (new \CreatePermissionTables())->up();
    }

    private function signIn(): void
    {
        Sanctum::actingAs(User::forceCreate(['mobile' => '09120000000']));
    }

    private function enable(bool $activate = true): void
    {
        SpadAiAssistantSetting::create([
            'enabled' => true,
            'api_key_encrypted' => Crypt::encryptString('test-key'),
            'daily_limit' => 1,
        ]);
        if ($activate) {
            DB::table(SpadToolsApiSettings::TABLE)->insert([
                'id' => 1,
                'verified_fingerprint' => SpadToolsApiSettings::connection()['fingerprint'],
                'verified_at' => now(),
                'activated_at' => now(),
            ]);
        }
    }

    private function signInAdmin(bool $super = true): void
    {
        $admin = new Admin();
        $admin->id = 50;
        if ($super) {
            $roleId = DB::table('roles')->insertGetId(['name' => 'Super Admin', 'title' => 'Super Admin', 'guard_name' => 'admin']);
            $admin->roles()->attach($roleId);
        }
        $this->actingAs($admin, 'admin');
        Sanctum::actingAs($admin);
    }

    public function test_status_and_submission_require_authentication_and_enabled_key()
    {
        Http::fake();
        $this->getJson(self::ROOT . 'status')->assertUnauthorized();
        $this->postJson(self::ROOT . '298', [])->assertUnauthorized();
        $this->signIn();
        $this->getJson(self::ROOT . 'status')->assertOk()->assertExactJson(['data' => ['configured' => false]]);
        $this->postJson(self::ROOT . '298', ['brief' => 'طرح اداری', 'consent' => true])->assertStatus(503);
        Http::assertNothingSent();
        $this->enable();
        $this->getJson(self::ROOT . 'status')->assertOk()->assertExactJson(['data' => ['configured' => true]]);
    }

    public function test_uses_encrypted_admin_key_and_limits_text_requests()
    {
        $this->signIn();
        $this->enable();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'پیش‌نویس پروپوزال']]]],
        ])]);
        $input = ['brief' => 'طرح اولیه بازسازی خانه', 'consent' => true];
        $this->postJson(self::ROOT . '298', $input)->assertOk()->assertExactJson([
            'data' => ['type' => 'text', 'text' => 'پیش‌نویس پروپوزال'],
        ]);
        $this->postJson(self::ROOT . '298', $input)->assertStatus(429);
        Http::assertSentCount(1);
        Http::assertSent(fn (ProviderRequest $request) => $request->hasHeader('Authorization', 'Bearer test-key')
            && $request['store'] === false && $request['input'][0]['content'][0]['text'] === $input['brief']);
    }

    public function test_routes_image_generation_without_accepting_non_catalog_tools()
    {
        $this->signIn();
        $this->enable();
        Http::fake(['https://api.openai.com/v1/images/generations' => Http::response(['data' => [['b64_json' => self::PNG]]])]);
        $this->postJson(self::ROOT . '300', ['brief' => 'معرفی ملک', 'consent' => true])->assertNotFound();
        $this->postJson(self::ROOT . '299', ['brief' => 'پوستر معرفی ملک', 'consent' => false])->assertUnprocessable();
        $this->postJson(self::ROOT . '299', ['brief' => 'پوستر معرفی ملک', 'consent' => true])->assertOk()
            ->assertJsonPath('data.type', 'image')
            ->assertJsonPath('data.png', self::PNG);
        Http::assertSentCount(1);
        Http::assertSent(fn (ProviderRequest $request) => $request->url() === 'https://api.openai.com/v1/images/generations'
            && $request['model'] === 'gpt-image-2.6-flare');
    }

    public function test_requires_reference_for_edit_and_hides_provider_errors()
    {
        $this->signIn();
        $this->enable();
        Http::fake(['https://api.openai.com/v1/images/edits' => Http::response(['error' => ['message' => 'private-provider-error']], 403)]);
        $this->postJson(self::ROOT . '281', ['brief' => 'اتاق نشیمن', 'consent' => true])->assertUnprocessable();
        Http::assertNothingSent();
        $file = UploadedFile::fake()->createWithContent('room.png', base64_decode(self::PNG));
        $this->post(self::ROOT . '281', ['brief' => 'اتاق نشیمن', 'consent' => '1', 'image' => $file], ['Accept' => 'application/json'])
            ->assertStatus(502)->assertJsonMissing(['message' => 'private-provider-error']);
        Http::assertSentCount(1);
    }

    public function test_admin_validation_and_manual_activation_are_distinct_and_single_use()
    {
        $root = '/api/admin/spad-tools-api';
        $this->signInAdmin(false);
        $this->getJson($root)->assertForbidden();
        $this->signInAdmin();
        $this->enable(false);
        $this->getJson($root)->assertOk()->assertJsonPath('data.active', false)->assertJsonMissing(['api_key' => 'test-key']);
        Http::fake([
            'https://api.openai.com/v1/models/gpt-4.1-mini' => Http::response(['id' => 'gpt-4.1-mini']),
            'https://api.openai.com/v1/models/' . SpadToolsApiSettings::IMAGE_MODEL => Http::response(['id' => SpadToolsApiSettings::IMAGE_MODEL]),
        ]);
        $code = $this->postJson($root . '/verify')->assertOk()->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.active', false)->json('data.activation_code');
        $this->assertNotSame($code, DB::table(SpadToolsApiSettings::TABLE)->find(1)->activation_hash);
        $this->postJson($root . '/activate', ['activation_code' => '1234567890ABCDEF'])->assertStatus(422);
        $this->postJson($root . '/activate', ['activation_code' => $code])->assertOk()->assertJsonPath('data.active', true);
        $this->postJson($root . '/activate', ['activation_code' => $code])->assertStatus(422);
        $this->assertArrayNotHasKey('activation_code', $this->getJson($root)->json('data'));
        SpadAiAssistantSetting::query()->first()->update(['api_key_encrypted' => Crypt::encryptString('replaced-key')]);
        $this->getJson($root)->assertJsonPath('data.active', false)->assertJsonPath('data.verified', false);
    }

    public function test_dedicated_key_is_encrypted_and_failed_verification_keeps_tools_disabled()
    {
        $root = '/api/admin/spad-tools-api';
        $this->signInAdmin();
        $secret = 'dedicated-test-key-0000';
        $this->putJson($root, ['source' => 'dedicated', 'api_key' => $secret])
            ->assertOk()->assertJsonPath('data.source', 'dedicated')->assertJsonPath('data.active', false);
        $cipher = DB::table(SpadToolsApiSettings::TABLE)->find(1)->api_key_encrypted;
        $this->assertNotSame($secret, $cipher);
        $this->assertSame($secret, Crypt::decryptString($cipher));
        Http::fake(['https://api.openai.com/v1/models/*' => Http::response([], 403)]);
        $this->postJson($root . '/verify')->assertStatus(422);
        $this->getJson($root)->assertJsonPath('data.active', false)->assertJsonPath('data.verified', false);
    }

    public function test_ocr_requires_active_tool_settings_and_preserves_original_language()
    {
        $this->signIn();
        $this->enable(false);
        $file = UploadedFile::fake()->createWithContent('text.png', base64_decode(self::PNG));
        $input = ['brief' => 'متن خوانا را استخراج کن.', 'consent' => '1', 'image' => $file];
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Apartment 12']]]],
        ])]);
        $this->getJson(self::ROOT . 'status')->assertJsonPath('data.configured', false);
        $this->post(self::ROOT . '333', $input, ['Accept' => 'application/json'])->assertStatus(503);
        Http::assertNothingSent();

        DB::table(SpadToolsApiSettings::TABLE)->insert([
            'id' => 1,
            'verified_fingerprint' => SpadToolsApiSettings::connection()['fingerprint'],
            'verified_at' => now(),
            'activated_at' => now(),
        ]);
        $this->post(self::ROOT . '333', $input, ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.text', 'Apartment 12');
        Http::assertSent(fn (ProviderRequest $request) => $request['input'][0]['content'][1]['type'] === 'input_image'
            && strpos($request['instructions'], 'original language') !== false);
    }

    public function test_media_providers_are_verified_and_activated_independently()
    {
        $this->signInAdmin();
        Http::fake([
            'https://api.dev.runwayml.com/v1/organization' => Http::response(['creditBalance' => 42]),
            'https://api.remove.bg/v1.0/account' => Http::response(['data' => ['attributes' => ['credits' => 42]]]),
        ]);
        $root = '/api/admin/spad-tools-api/providers/';
        foreach (['runway', 'removebg'] as $provider) {
            $endpoint = $root . $provider;
            $this->putJson($endpoint, ['source' => 'dedicated', 'api_key' => $provider . '-fixture-private-key'])
                ->assertOk()->assertJsonPath('data.active', false);
            $code = $this->postJson($endpoint . '/verify')->assertOk()->assertJsonPath('data.verified', true)
                ->assertJsonPath('data.active', false)->json('data.activation_code');
            $this->postJson($endpoint . '/activate', ['activation_code' => $code])->assertOk()->assertJsonPath('data.active', true);
        }
        $this->postJson($root . 'runway/deactivate')->assertOk()->assertJsonPath('data.active', false);
        $this->getJson($root . 'removebg')->assertOk()->assertJsonPath('data.active', true);
        Http::assertSent(fn (ProviderRequest $request) => $request->hasHeader('X-Runway-Version', '2024-11-06')
            && $request->hasHeader('Authorization', 'Bearer runway-fixture-private-key'));
        Http::assertSent(fn (ProviderRequest $request) => $request->hasHeader('X-Api-Key', 'removebg-fixture-private-key'));
    }

    public function test_media_submission_respects_activation_and_protects_video_job_ownership()
    {
        $this->signIn();
        $root = '/api/spad-tools/media/';
        $videoId = '17f20503-6c24-4c16-946b-35dbbce2af2f';
        Http::fake([
            'https://api.dev.runwayml.com/v1/image_to_video' => Http::response(['id' => $videoId]),
            'https://api.dev.runwayml.com/v1/tasks/' . $videoId => Http::response([
                'status' => 'SUCCEEDED', 'output' => ['https://video.example.test/listing.mp4'],
            ]),
            'https://api.remove.bg/v1.0/removebg' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);
        $this->getJson($root . 'status/runway')->assertOk()->assertJsonPath('data.configured', false);
        $this->postJson($root . 'remove-background')->assertStatus(503);
        Http::assertNothingSent();
        foreach (['runway', 'removebg'] as $provider) {
            $id = SpadToolsApiSettings::PROVIDERS[$provider];
            DB::table(SpadToolsApiSettings::TABLE)->insert(['id' => $id, 'api_key_encrypted' => Crypt::encryptString($provider . '-key')]);
            DB::table(SpadToolsApiSettings::TABLE)->where('id', $id)->update([
                'verified_fingerprint' => SpadToolsApiSettings::connection($provider)['fingerprint'], 'activated_at' => now(),
            ]);
        }
        $file = UploadedFile::fake()->createWithContent('home.png', base64_decode(self::PNG));
        $body = ['image' => $file, 'consent' => '1'];
        $this->post($root . 'remove-background', $body, ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.png', self::PNG);
        $job = $this->post($root . 'video', $body + ['brief' => 'حرکت آرام دوربین'], ['Accept' => 'application/json'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertNotSame($videoId, $job);
        $this->getJson($root . 'video/' . $job)->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->signIn();
        $this->getJson($root . 'video/' . $job)->assertNotFound();
        Http::assertSentCount(3);
    }

    public function test_cloudconvert_jobs_follow_allowlisted_formats_and_owner_isolation()
    {
        $this->signInAdmin();
        $cloud = '/api/admin/spad-tools-api/providers/cloudconvert';
        $providerId = '17f20503-6c24-4c16-946b-35dbbce2af2f';
        Http::fake([
            'https://api.cloudconvert.com/v2/jobs?*' => Http::response(['data' => []]),
            'https://api.cloudconvert.com/v2/jobs/' . $providerId => Http::response(['data' => [
                'status' => 'finished', 'tasks' => [['name' => 'download', 'result' => ['files' => [['url' => 'https://storage.example.test/output.docx']]]]],
            ]]),
            'https://api.cloudconvert.com/v2/jobs' => Http::response(['data' => ['id' => $providerId]], 201),
        ]);
        $this->putJson($cloud, ['source' => 'dedicated', 'api_key' => 'cloudconvert-fixture-key'])
            ->assertOk()->assertJsonPath('data.active', false);
        $code = $this->postJson($cloud . '/verify')->assertOk()->json('data.activation_code');
        $this->postJson($cloud . '/activate', ['activation_code' => $code])->assertOk()->assertJsonPath('data.active', true);

        $this->signIn();
        $root = '/api/spad-tools/convert/jobs/';
        $this->postJson($root . '400', [])->assertNotFound();
        $file = UploadedFile::fake()->createWithContent('first.pdf', '%PDF-1.7 mock contents for HTTP test');
        $bad = UploadedFile::fake()->createWithContent('wrong.pdf', 'not a pdf');
        $this->post($root . '329', ['file' => $bad, 'consent' => '1'], ['Accept' => 'application/json'])->assertStatus(422);
        $handle = $this->post($root . '329', ['file' => $file, 'consent' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertNotSame($providerId, $handle);
        $this->getJson($root . $handle)->assertJsonPath('data.url', 'https://storage.example.test/output.docx');
        $this->signIn();
        $this->getJson($root . $handle)->assertNotFound();
        Http::assertSent(fn (ProviderRequest $request) => $request->method() === 'POST'
            && $request['tasks']['convert']['input_format'] === 'pdf'
            && $request['tasks']['convert']['output_format'] === 'docx');
    }

    public static function openAiRoutes(): array
    {
        $routes = [];
        foreach ([281, 282, 288, 289, 291, 292, 293, 294, 295, 296] as $id) {
            $routes[$id] = [$id, 'images/edits', true, 'image'];
        }
        foreach ([283, 284, 285, 286, 287, 290, 299] as $id) {
            $routes[$id] = [$id, 'images/generations', false, 'image'];
        }
        $routes[297] = [297, 'responses', true, 'text'];
        $routes[298] = [298, 'responses', false, 'text'];
        $routes[333] = [333, 'responses', true, 'text'];

        return $routes;
    }

    /** @dataProvider openAiRoutes */
    public function test_each_openai_tool_calls_its_expected_endpoint(int $id, string $endpoint, bool $reference, string $type): void
    {
        $this->signIn();
        $this->enable();
        $url = 'https://api.openai.com/v1/' . $endpoint;
        $response = $type === 'image'
            ? ['data' => [['b64_json' => self::PNG]]]
            : ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => 'نتیجه آزمایشی']]]]];
        Http::fake([$url => Http::response($response), '*' => Http::response([], 500)]);
        $payload = ['brief' => 'شرح پروژه آزمایشی', 'consent' => '1'];
        if ($reference) {
            $payload['image'] = UploadedFile::fake()->createWithContent('reference.png', base64_decode(self::PNG));
        }

        $this->post(self::ROOT . $id, $payload, ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.type', $type);
        Http::assertSentCount(1);
        Http::assertSent(fn (ProviderRequest $request) => $request->url() === $url);
    }

    public static function cloudConvertRoutes(): array
    {
        return [
            329 => [329, 'pdf', 'docx', '%PDF-1.7'],
            330 => [330, 'docx', 'pdf', "PK\x03\x04"],
            331 => [331, 'xlsx', 'pdf', "PK\x03\x04"],
            348 => [348, 'heic', 'jpg', "\x00\x00\x00\x18ftypheic"],
            361 => [361, 'dwg', 'pdf', 'AC1032'],
            366 => [366, 'dwg', 'pdf', 'AC1032'],
            368 => [368, 'dwg', 'dxf', 'AC1032'],
        ];
    }

    /** @dataProvider cloudConvertRoutes */
    public function test_each_cloudconvert_tool_dispatches_its_expected_formats(int $id, string $input, string $output, string $bytes): void
    {
        $this->signInAdmin();
        $cloud = '/api/admin/spad-tools-api/providers/cloudconvert';
        $url = 'https://api.cloudconvert.com/v2/jobs';
        Http::fake([
            $url . '?*' => Http::response(['data' => []]),
            $url => Http::response(['data' => ['id' => '17f20503-6c24-4c16-946b-35dbbce2af2f']], 201),
            '*' => Http::response([], 500),
        ]);
        $this->putJson($cloud, ['source' => 'dedicated', 'api_key' => 'cloudconvert-fixture-key'])->assertOk();
        $code = $this->postJson($cloud . '/verify')->assertOk()->json('data.activation_code');
        $this->postJson($cloud . '/activate', ['activation_code' => $code])->assertOk();

        $this->signIn();
        $file = UploadedFile::fake()->createWithContent('sample.' . $input, $bytes);
        $this->post('/api/spad-tools/convert/jobs/' . $id, ['file' => $file, 'consent' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending');
        Http::assertSent(fn (ProviderRequest $request) => $request->url() === $url && $request->method() === 'POST'
            && $request['tasks']['convert']['input_format'] === $input
            && $request['tasks']['convert']['output_format'] === $output
            && $request['tasks']['download']['inline'] === ($id === 361));
    }

    public function test_catalog_covers_only_configured_text_vision_and_image_tools()
    {
        $this->assertSame(array_merge(range(281, 299), [333]), array_keys(SpadToolAiCatalog::TASKS));
    }
}
