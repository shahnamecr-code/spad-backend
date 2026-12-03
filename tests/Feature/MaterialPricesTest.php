<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MaterialPricesTest extends TestCase
{
    private const PUBLIC_URL = '/api/materials/prices';
    private const ADMIN_URL = '/api/admin/materials/prices';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        require_once database_path('migrations/2026_10_30_150000_create_spad_material_prices.php');
        require_once database_path('migrations/2026_10_30_160000_add_offer_range_to_spad_materials.php');
        (new \CreateSpadMaterialPrices)->up();
        (new \AddOfferRangeToSpadMaterials)->up();
    }

    public function test_the_catalog_is_public_but_all_six_management_routes_require_an_admin(): void
    {
        $this->getJson(self::PUBLIC_URL)->assertOk()->assertJsonPath('data.materials.0.sku', 'spad-material-001');
        $routes = [
            ['GET', ''], ['POST', '/settings'], ['POST', '/items'],
            ['PUT', '/items/1'], ['GET', '/items/1/history'], ['POST', '/sync'],
        ];
        foreach ($routes as [$method, $path]) {
            $this->json($method, self::ADMIN_URL . $path)->assertUnauthorized();
        }

        Sanctum::actingAs((new User)->forceFill(['id' => 1]));
        foreach ($routes as [$method, $path]) {
            $this->json($method, self::ADMIN_URL . $path)->assertUnauthorized();
        }
    }

    public function test_an_admin_can_clear_a_quote_without_deleting_history_and_replace_a_range_with_a_manual_price(): void
    {
        $this->actingAs((new Admin)->forceFill(['id' => 1]), 'admin');
        $this->getJson(self::ADMIN_URL)->assertOk()->assertJsonPath('data.materials.0.sku', 'spad-material-001');
        $item = DB::table('material_price_products')->where('sku', 'spad-material-001')->first();
        $url = self::ADMIN_URL . '/items/' . $item->id;
        $fields = [
            'sku' => $item->sku, 'name' => $item->name, 'category' => $item->category,
            'unit' => $item->unit, 'enabled' => true, 'featured' => false, 'sort_order' => 1,
        ];
        $this->putJson($url, $fields + ['price_toman' => 1000])->assertOk();
        DB::table('material_price_products')->where('id', $item->id)->update([
            'price_max_toman' => 1500, 'source_type' => 'public', 'source_url' => 'https://example.test/quote',
        ]);
        $this->putJson($url, $fields)->assertOk()->assertJsonPath('data.price_toman', 1000);
        $this->putJson($url, $fields + ['price_toman' => 2000])->assertOk()
            ->assertJsonPath('data.price_toman', 2000)->assertJsonPath('data.price_max_toman', null);

        $this->putJson($url, $fields + ['price_toman' => null])->assertOk()
            ->assertJsonPath('data.price_toman', null)->assertJsonPath('data.price_max_toman', null)
            ->assertJsonPath('data.source_type', 'pending')->assertJsonPath('data.source_updated_at', null);
        $this->getJson(self::PUBLIC_URL)->assertOk()->assertJsonPath('data.materials.0.price_toman', null);
        $this->getJson($url . '/history')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_an_uninitialised_catalog_returns_service_unavailable(): void
    {
        DB::table('material_price_settings')->where('id', 1)->delete();
        $this->getJson(self::PUBLIC_URL)->assertStatus(503);
    }
}
