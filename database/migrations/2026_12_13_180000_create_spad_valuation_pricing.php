<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateSpadValuationPricing extends Migration
{
    public function up()
    {
        // Keep the rate out of the website's public settings groups.
        Schema::create('spad_valuation_pricing', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('increase_bps')->default(0);
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
        DB::table('spad_valuation_pricing')->insert(['id' => 1]);
    }

    public function down()
    {
        Schema::dropIfExists('spad_valuation_pricing');
    }
}
