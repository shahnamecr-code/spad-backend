<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSpadEngineeringMemberships extends Migration
{
    public function up()
    {
        Schema::create('spad_engineering_memberships', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('profession', 16);
            $table->timestamp('created_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('spad_engineering_memberships');
    }
}
