<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPublicAccountActivityToUsers extends Migration
{
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('public_last_login_at')->nullable();
            $table->timestamp('public_last_seen_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['public_last_seen_at']);
            $table->dropColumn(['public_last_login_at', 'public_last_seen_at']);
        });
    }
}
