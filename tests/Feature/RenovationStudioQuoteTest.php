<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RenovationStudioQuoteTest extends TestCase
{
    private const DESIGNS = '/api/online-renovation/studio/designs';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        require_once database_path('migrations/2026_11_01_000000_create_spad_online_renovation.php');
        require_once database_path('migrations/2026_11_01_011000_add_spad_renovation_design_catalog.php');
        require_once database_path('migrations/2026_11_12_140000_spad_renovation_studio.php');
        (new \CreateSpadOnlineRenovation)->up();
        (new \AddSpadRenovationDesignCatalog)->up();
        (new \SpadRenovationStudio)->up();
        Sanctum::actingAs((new User)->forceFill(['id' => 1]));
    }

    public function test_studio_returns_the_count_of_unpriced_lines_from_a_saved_classic_invoice(): void
    {
        $invoice = ['pricing_pending' => true, 'unpriced_items' => 3, 'total_toman' => 500000];
        $id = DB::table('spad_renovation_projects')->insertGetId([
            'user_id' => 1, 'source_type' => 'studio', 'title' => 'Test design',
            'invoice' => json_encode($invoice),
        ]);
        $this->getJson(self::DESIGNS . '/' . $id)->assertOk()
            ->assertJsonPath('data.quote.pricing_pending', 3)
            ->assertJsonPath('data.quote.total_toman', 500000);

        $this->assertSame($invoice, json_decode(DB::table('spad_renovation_projects')->where('id', $id)->value('invoice'), true));
    }

    public function test_an_existing_draft_keeps_its_tour_and_cannot_be_rewritten_after_submission_or_review(): void
    {
        foreach (['advertisements', 'admins'] as $table) {
            Schema::create($table, function (Blueprint $table) { $table->id(); });
        }
        require_once database_path('migrations/2026_08_09_180000_create_virtual_tour_studio_tables.php');
        (new \CreateVirtualTourStudioTables)->up();
        DB::table('advertisements')->insert(['id' => 1]);
        DB::table('virtual_tours')->insert([
            ['id' => 1, 'advertisement_id' => 1, 'title' => 'First', 'slug' => 'first', 'status' => 'published'],
            ['id' => 2, 'advertisement_id' => 1, 'title' => 'Second', 'slug' => 'second', 'status' => 'published'],
        ]);
        $product = DB::table('spad_renovation_assets')->where('surface', 'floor')
            ->whereNotNull('unit_price_toman')->where('unit_price_toman', '>', 0)->first();
        $payload = [
            'title' => 'Draft', 'tour_id' => 1, 'state' => ['v' => 1],
            'items' => [['scene' => 'living', 'target' => 'floor', 'product' => $product->code, 'qty' => 10]],
        ];

        $saved = $this->postJson(self::DESIGNS, $payload)->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.tour_id', 1);
        $id = $saved->json('data.id');
        $this->assertNotEmpty($saved->json('data.quote.number'));
        $url = self::DESIGNS . '/' . $id;

        $this->putJson($url, array_replace($payload, ['tour_id' => 2]))->assertStatus(422);
        $this->putJson($url, array_replace($payload, ['title' => 'Updated']))
            ->assertOk()->assertJsonPath('data.title', 'Updated');
        $this->postJson($url . '/submit')->assertOk()->assertJsonPath('data.status', 'completed');
        $this->putJson($url, $payload)->assertStatus(409);

        DB::table('spad_renovation_projects')->where('id', $id)->update(['status' => 'reviewed', 'admin_note' => 'Verified']);
        $this->postJson($url . '/submit')->assertOk()->assertJsonPath('data.status', 'reviewed');
        $this->postJson($url . '/submit')->assertOk();
        $this->postJson($url . '/submit')->assertOk();
        $this->postJson($url . '/submit')->assertStatus(429);
        $this->putJson($url, $payload)->assertStatus(409);
        $this->assertDatabaseCount('spad_renovation_projects', 1);
        $this->assertDatabaseHas('spad_renovation_projects', ['id' => $id, 'title' => 'Updated', 'admin_note' => 'Verified', 'status' => 'reviewed']);
    }
}
