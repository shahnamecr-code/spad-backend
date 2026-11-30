<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpadToolsNativeTest extends TestCase
{
    private const ROOT = '/api/spad-tools/native/';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('mobile')->nullable();
            $table->timestamps();
        });
        require_once database_path('migrations/2026_11_30_150000_create_spad_engineering_memberships.php');
        (new \CreateSpadEngineeringMemberships())->up();
    }

    public function test_authentication_and_file_type_are_validated_before_processing(): void
    {
        Http::fake();
        $this->postJson(self::ROOT . '329')->assertUnauthorized();
        $user = User::forceCreate(['mobile' => '09120000000']);
        Sanctum::actingAs($user);
        $this->postJson('/api/spad-tools/access', ['profession' => 'engineer'])->assertOk();
        $this->postJson(self::ROOT . '999')->assertNotFound();
        $fake = UploadedFile::fake()->createWithContent('wrong.pdf', 'incorrect signature');
        $this->post(self::ROOT . '329', ['file' => $fake], ['Accept' => 'application/json'])->assertUnprocessable();
        config(['spad_native_tools.python' => '/nonexistent/spad-worker']);
        $file = UploadedFile::fake()->createWithContent('input.pdf', '%PDF-1.7');
        $this->post(self::ROOT . '329', ['file' => $file], ['Accept' => 'application/json'])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_real_worker_returns_private_binary_output(): void
    {
        if (!getenv('SPAD_NATIVE_INTEGRATION')) {
            $this->markTestSkipped('Set SPAD_NATIVE_INTEGRATION with the local worker dependencies installed.');
        }
        $fixture = getenv('SPAD_NATIVE_TEST_FIXTURES');
        $cases = [
            292 => ['source.png', 'image/png', "\x89PNG", ['x' => 12, 'y' => 16, 'width' => 28, 'height' => 32]],
            293 => ['source.png', 'image/png', "\x89PNG", ['x' => 12, 'y' => 16, 'width' => 28, 'height' => 32, 'color' => '#b98d70']],
            296 => ['source.png', 'image/png', "\x89PNG"],
            300 => ['source.png', 'video/mp4', '', ['motion' => 'zoom-out']],
            333 => ['ocr.png', 'text/plain; charset=UTF-8', '', ['language' => 'fas+eng']],
            329 => ['source.pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', "PK\x03\x04"],
            330 => ['source.docx', 'application/pdf', '%PDF-'],
            331 => ['source.xlsx', 'application/pdf', '%PDF-'],
            348 => ['source.heic', 'image/jpeg', "\xFF\xD8\xFF"],
            349 => ['source.png', 'image/png', "\x89PNG"],
            361 => ['source.dwg', 'application/pdf', '%PDF-'],
            366 => ['source.dwg', 'application/pdf', '%PDF-'],
            368 => ['source.dwg', 'application/dxf', ''],
        ];
        Http::fake();
        $user = User::forceCreate(['mobile' => '09120000000']);
        Sanctum::actingAs($user);
        $this->postJson('/api/spad-tools/access', ['profession' => 'engineer'])->assertOk();
        foreach ($cases as $tool => $case) {
            if ($tool === 329) $this->travel(11)->minutes();
            [$name, $mime, $signature] = $case;
            $file = UploadedFile::fake()->createWithContent($name, file_get_contents($fixture . '/' . $name));
            $response = $this->post(self::ROOT . $tool, ['file' => $file] + ($case[3] ?? []), ['Accept' => 'application/json']);
            $this->assertSame(200, $response->getStatusCode(), 'Tool ' . $tool . ': ' . ($response->getStatusCode() === 200 ? '' : $response->getContent()));
            $response->assertHeader('Content-Type', $mime)->assertHeader('Cache-Control', 'no-store, private');
            $this->assertNotEmpty($response->getContent());
            if ($tool === 300) {
                $this->assertSame('ftyp', substr($response->getContent(), 4, 4));
            } elseif ($tool === 333) {
                $this->assertStringContainsString('SPAD LOCAL OCR', $response->getContent());
                $this->assertStringContainsString('ساختمان', $response->getContent());
            } elseif ($tool === 368) {
                $this->assertStringContainsString('ENTITIES', $response->getContent());
            } else {
                $this->assertStringStartsWith($signature, $response->getContent());
            }
        }
        Http::assertNothingSent();
    }
}
