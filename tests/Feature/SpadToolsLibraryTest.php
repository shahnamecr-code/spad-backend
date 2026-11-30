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
        require_once database_path('migrations/2026_11_30_150000_create_spad_engineering_memberships.php');
        (new \CreateSpadEngineeringMemberships())->up();
        require_once database_path('migrations/2026_11_30_130000_create_spad_tools_library.php');
        (new \CreateSpadToolsLibrary())->up();
    }

    public function test_guest_cannot_read_library(): void
    {
        $this->getJson(self::ROOT)->assertUnauthorized();
    }

    public function test_enrollment_requires_own_authenticated_customer_account(): void
    {
        $access = '/api/spad-tools/access';
        $this->postJson($access, ['profession' => 'architect'])->assertUnauthorized();
        $user = User::forceCreate(['mobile' => '09120000000']);
        Sanctum::actingAs($user);
        $this->getJson($access)->assertOk()->assertJsonPath('data.profession', null);
        $this->getJson(self::ROOT)->assertForbidden();
        $this->postJson($access, ['profession' => 'invalid'])->assertUnprocessable();
        $this->postJson($access, ['profession' => 'architect', 'user_id' => $user->id + 1])
            ->assertOk()->assertJsonPath('data.profession', 'architect');
        $this->getJson(self::ROOT)->assertOk();
        $this->assertDatabaseHas('spad_engineering_memberships', ['user_id' => $user->id, 'profession' => 'architect']);
        $this->assertDatabaseCount('spad_engineering_memberships', 1);
    }

    public function test_preferences_and_encrypted_calculation_are_private_and_replaceable(): void
    {
        $owner = User::forceCreate(['mobile' => '09120000000']);
        $other = User::forceCreate(['mobile' => '09120000001']);
        Sanctum::actingAs($owner);
        $this->postJson('/api/spad-tools/access', ['profession' => 'engineer'])->assertOk();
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
        $this->postJson('/api/spad-tools/access', ['profession' => 'engineer'])->assertOk();
        $this->getJson(self::ROOT)->assertJsonPath('data.preferences', null)->assertJsonCount(0, 'data.results');
        $this->deleteJson(self::ROOT . '/results/35')->assertOk();
        Sanctum::actingAs($owner);
        $this->postJson('/api/spad-tools/access', ['profession' => 'engineer'])->assertOk();
        $this->getJson(self::ROOT)->assertJsonCount(1, 'data.results');
        $this->deleteJson(self::ROOT . '/results/35')->assertOk();
        $this->getJson(self::ROOT)->assertJsonCount(0, 'data.results');
    }

    public function test_rejects_invalid_preferences_and_calculations(): void
    {
        Sanctum::actingAs(User::forceCreate(['mobile' => '09120000000']));
        $this->postJson('/api/spad-tools/access', ['profession' => 'engineer'])->assertOk();
        $this->putJson(self::ROOT . '/preferences', ['favorites' => [0, 1, 1], 'recent' => [421]])
            ->assertUnprocessable()->assertJsonValidationErrors(['favorites.0', 'favorites.1', 'recent.0']);
        $this->putJson(self::ROOT . '/results/421', [])->assertNotFound();
        $this->putJson(self::ROOT . '/results/35', ['name' => 'Test', 'inputs' => ['field' => [123]], 'result' => '123'])
            ->assertUnprocessable()->assertJsonValidationErrors('inputs.field');
    }
}
