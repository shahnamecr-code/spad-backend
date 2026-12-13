<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSpadValuationEvents extends Migration
{
    public function up()
    {
        Schema::create('spad_valuation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->string('source', 16);
            $table->string('stage', 12);
            $table->unsignedSmallInteger('status_code');
            $table->boolean('from_cache');
            $table->string('property_kind', 16)->nullable();
            $table->char('mobile_hash', 64)->nullable()->index();
            $table->char('postal_hash', 64)->nullable()->index();
            $table->text('details_encrypted');
            $table->index(['created_at', 'id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('spad_valuation_events');
    }
}
