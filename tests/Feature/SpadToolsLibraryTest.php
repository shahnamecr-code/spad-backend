<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpadToolsLibraryTest extends TestCase
{
    private const ROOT = '/api/spad-tools/library';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('B', 32))]);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('mobile')->nullable();
            $table->timestamps();
        });
        require_once database_path('migrations/2026_11_30_130000_create_spad_tools_library.php');
        (new \CreateSpadToolsLibrary())->up();
    }

    public function test_guest_cannot_read_library(): void
    {
        $this->getJson(self::ROOT)->assertUnauthorized();
    }

    public function test_preferences_and_encrypted_calculation_are_private_and_replaceable(): void
    {
        $owner = User::forceCreate(['mobile' => '09120000000']);
        $other = User::forceCreate(['mobile' => '09120000001']);
        Sanctum::actingAs($owner);
        $this->getJson(self::ROOT)->assertJsonPath('data.preferences', null);
        $this->putJson(self::ROOT . '/preferences', ['favorites' => [35], 'recent' => [20, 35]])->assertOk();
        $calculation = ['name' => 'برآورد', 'project' => 'پروژه', 'inputs' => ['area' => '23'], 'result' => 'نتیجه خصوصی'];
        $this->putJson(self::ROOT . '/results/35', $calculation)->assertOk();
        $calculation['inputs']['area'] = '26';
        $this->putJson(self::ROOT . '/results/35', $calculation)->assertOk();
        $this->assertDatabaseCount('spad_tools_saved_results', 1);
        $this->assertStringNotContainsString($calculation['result'], DB::table('spad_tools_saved_results')->value('result'));
        $this->getJson(self::ROOT)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.preferences.recent', [20, 35])
            ->assertJsonPath('data.results.0.calculation', $calculation);

        Sanctum::actingAs($other);
        $this->getJson(self::ROOT)->assertJsonPath('data.preferences', null)->assertJsonCount(0, 'data.results');
        $this->deleteJson(self::ROOT . '/results/35')->assertOk();
        Sanctum::actingAs($owner);
        $this->getJson(self::ROOT)->assertJsonCount(1, 'data.results');
        $this->deleteJson(self::ROOT . '/results/35')->assertOk();
        $this->getJson(self::ROOT)->assertJsonCount(0, 'data.results');
    }

    public function test_rejects_invalid_preferences_and_calculations(): void
    {
        Sanctum::actingAs(User::forceCreate(['mobile' => '09120000000']));
        $this->putJson(self::ROOT . '/preferences', ['favorites' => [0, 1, 1], 'recent' => [421]])
            ->assertUnprocessable()->assertJsonValidationErrors(['favorites.0', 'favorites.1', 'recent.0']);
        $this->putJson(self::ROOT . '/results/421', [])->assertNotFound();
        $this->putJson(self::ROOT . '/results/35', ['name' => 'Test', 'inputs' => ['field' => [123]], 'result' => '123'])
            ->assertUnprocessable()->assertJsonValidationErrors('inputs.field');
    }
}
