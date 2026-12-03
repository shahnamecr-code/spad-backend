<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RenovationStudioQuoteTest extends TestCase
{
    public function test_studio_returns_the_count_of_unpriced_lines_from_a_saved_classic_invoice(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        require_once database_path('migrations/2026_11_01_000000_create_spad_online_renovation.php');
        require_once database_path('migrations/2026_11_01_011000_add_spad_renovation_design_catalog.php');
        require_once database_path('migrations/2026_11_12_140000_spad_renovation_studio.php');
        (new \CreateSpadOnlineRenovation)->up();
        (new \AddSpadRenovationDesignCatalog)->up();
        (new \SpadRenovationStudio)->up();

        $invoice = ['pricing_pending' => true, 'unpriced_items' => 3, 'total_toman' => 500000];
        $id = DB::table('spad_renovation_projects')->insertGetId([
            'user_id' => 1, 'source_type' => 'studio', 'title' => 'Test design',
            'invoice' => json_encode($invoice),
        ]);
        Sanctum::actingAs((new User)->forceFill(['id' => 1]));
        $this->getJson('/api/online-renovation/studio/designs/' . $id)->assertOk()
            ->assertJsonPath('data.quote.pricing_pending', 3)
            ->assertJsonPath('data.quote.total_toman', 500000);

        $this->assertSame($invoice, json_decode(DB::table('spad_renovation_projects')->where('id', $id)->value('invoice'), true));
    }
}
