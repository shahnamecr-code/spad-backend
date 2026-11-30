<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpadToolsNativeTest extends TestCase
{
    private const ROOT = '/api/spad-tools/native/';

    public function test_authentication_and_file_type_are_validated_before_processing(): void
    {
        Http::fake();
        $this->postJson(self::ROOT . '329')->assertUnauthorized();
        $user = new User();
        $user->id = 320;
        Sanctum::actingAs($user);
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
        $user = new User();
        $user->id = 321;
        Sanctum::actingAs($user);
        foreach ($cases as $tool => [$name, $mime, $signature]) {
            $file = UploadedFile::fake()->createWithContent($name, file_get_contents($fixture . '/' . $name));
            $response = $this->post(self::ROOT . $tool, ['file' => $file], ['Accept' => 'application/json']);
            $this->assertSame(200, $response->getStatusCode(), 'Tool ' . $tool . ': ' . ($response->getStatusCode() === 200 ? '' : $response->getContent()));
            $response->assertHeader('Content-Type', $mime)->assertHeader('Cache-Control', 'no-store, private');
            $this->assertNotEmpty($response->getContent());
            if ($tool === 368) {
                $this->assertStringContainsString('ENTITIES', $response->getContent());
            } else {
                $this->assertStringStartsWith($signature, $response->getContent());
            }
        }
        Http::assertNothingSent();
    }
}
