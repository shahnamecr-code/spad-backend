<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSpadToolsApiSettings extends Migration
{
    public function up()
    {
        Schema::create('spad_tools_api_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->text('api_key_encrypted')->nullable();
            $table->string('verified_fingerprint', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('activation_hash')->nullable();
            $table->timestamp('activation_expires_at')->nullable();
            $table->timestamp('activated_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('spad_tools_api_settings');
    }
}
