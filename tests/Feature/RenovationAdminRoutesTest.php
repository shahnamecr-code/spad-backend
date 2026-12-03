<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RenovationAdminRoutesTest extends TestCase
{
    private const PREFIX = '/api/admin/online-renovation';

    public function test_all_administration_routes_are_registered_and_require_the_admin_guard(): void
    {
        $routes = [
            ['GET', '/projects'],
            ['GET', '/projects/1'],
            ['PATCH', '/projects/1'],
            ['GET', '/projects/1/media/1'],
            ['GET', '/rates'],
            ['PUT', '/rates/paint'],
            ['GET', '/assets'],
            ['POST', '/assets'],
            ['PUT', '/assets/1'],
            ['DELETE', '/assets/1'],
            ['POST', '/assets/1/reference'],
        ];

        foreach ($routes as [$method, $path]) {
            $this->json($method, self::PREFIX . $path)->assertUnauthorized();
        }

        Sanctum::actingAs((new User)->forceFill(['id' => 1]));
        foreach ($routes as [$method, $path]) {
            $this->json($method, self::PREFIX . $path)->assertUnauthorized();
        }
    }

    public function test_an_administrator_can_read_and_update_rates(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        require_once database_path('migrations/2026_11_01_000000_create_spad_online_renovation.php');
        (new \CreateSpadOnlineRenovation)->up();

        $this->actingAs((new Admin)->forceFill(['id' => 1]), 'admin');
        $this->getJson(self::PREFIX . '/rates')
            ->assertOk()
            ->assertJsonFragment(['code' => 'paint', 'price_toman' => 350000]);

        $this->putJson(self::PREFIX . '/rates/paint', [
            'price_toman' => 360000,
            'days' => 3,
            'enabled' => true,
        ])->assertOk();

        $this->assertDatabaseHas('spad_renovation_rates', ['code' => 'paint', 'price_toman' => 360000, 'days' => 3]);
    }
}
