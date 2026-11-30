<?php

namespace Tests\Feature;

use App\Models\SpadAiAssistantSetting;
use App\Models\User;
use App\Services\SpadToolAiCatalog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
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
    }

    private function signIn(): void
    {
        Sanctum::actingAs(User::forceCreate(['mobile' => '09120000000']));
    }

    private function enable(): void
    {
        SpadAiAssistantSetting::create([
            'enabled' => true,
            'api_key_encrypted' => Crypt::encryptString('test-key'),
            'daily_limit' => 1,
        ]);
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

    public function test_catalog_covers_only_configured_text_vision_and_image_tools()
    {
        $this->assertSame(range(281, 299), array_keys(SpadToolAiCatalog::TASKS));
    }
}
