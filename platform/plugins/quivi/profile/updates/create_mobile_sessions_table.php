<?php namespace Quivi\Profile\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

class CreateMobileSessionsTable extends Migration
{
    public function up()
    {
        Schema::create('quivi_profile_mobile_sessions', function ($table) {
            $table->engine = 'InnoDB';
            $table->char('id', 32)->primary();
            $table->unsignedInteger('user_id');
            $table->char('refresh_hash', 64);
            $table->char('password_fingerprint', 64);
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('max_expires_at');
            $table->index(['user_id', 'expires_at']);
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    public function down()
    {
        Schema::dropIfExists('quivi_profile_mobile_sessions');
    }
}
