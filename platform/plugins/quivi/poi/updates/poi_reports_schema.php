<?php namespace Quivi\Poi\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

class PoiReportsSchema extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('quivi_poi_reports')) {
            Schema::create('quivi_poi_reports', function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->unsignedInteger('poi_id');
                $table->unsignedInteger('user_id');
                $table->string('reason', 32);
                $table->text('description')->nullable();
                $table->timestamps();
                $table->unique(['poi_id', 'user_id']);
                $table->index('updated_at');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('quivi_poi_reports');
    }
}
