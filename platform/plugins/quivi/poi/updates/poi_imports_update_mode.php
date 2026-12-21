<?php namespace Quivi\Poi\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * CSV imports that overwrite existing POIs by id (PoiImport::MODE_UPDATE).
 */
class PoiImportsUpdateMode extends Migration
{
    const TABLE = 'quivi_poi_imports';

    public function up()
    {
        if (Schema::hasColumn(self::TABLE, 'mode')) {
            return;
        }

        Schema::table(self::TABLE, function ($table) {
            // insert | update
            $table->string('mode', 20)->default('insert')->after('id');
            $table->integer('updated_count')->unsigned()->default(0)->after('created_count');
            $table->integer('unchanged_count')->unsigned()->default(0)->after('updated_count');
        });
    }

    public function down()
    {
        if (Schema::hasColumn(self::TABLE, 'mode')) {
            Schema::table(self::TABLE, function ($table) {
                $table->dropColumn(['mode', 'updated_count', 'unchanged_count']);
            });
        }
    }
}
