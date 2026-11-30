<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSpadToolsRates extends Migration
{
    public function up()
    {
        Schema::create('spad_tools_rates', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64);
            $table->string('category', 24);
            $table->string('label', 120);
            $table->decimal('value', 18, 6);
            $table->string('unit', 80);
            $table->string('source', 250);
            $table->date('valid_from');
            $table->date('valid_until');
            $table->unsignedBigInteger('admin_id');
            $table->timestamp('created_at');
            $table->index(['code', 'valid_from', 'valid_until']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('spad_tools_rates');
    }
}
