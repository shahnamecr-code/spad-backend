<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSpadToolsLibrary extends Migration
{
    public function up()
    {
        Schema::create('spad_tools_preferences', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('preferences');
        });

        Schema::create('spad_tools_saved_results', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('tool_id');
            $table->mediumText('result');
            $table->timestamp('updated_at');
            $table->primary(['user_id', 'tool_id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('spad_tools_saved_results');
        Schema::dropIfExists('spad_tools_preferences');
    }
}
