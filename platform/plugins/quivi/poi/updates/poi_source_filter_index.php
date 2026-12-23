<?php namespace Quivi\Poi\Updates;

use Db;
use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * Index for the backend list filter "Origine" (Poi::scopeFilterSource): with deleted_at
 * last, the count of a source with tens of thousands of POIs is read from the index alone,
 * instead of reading every row through quivi_poi_pois_deleted_at_index.
 */
class PoiSourceFilterIndex extends Migration
{
    const INDEX = 'poi_filter_source_index';

    public function up()
    {
        if (!$this->hasIndex()) {
            Schema::table('quivi_poi_pois', function ($table) {
                $table->index(['source', 'deleted_at'], self::INDEX);
            });
        }
    }

    public function down()
    {
        if ($this->hasIndex()) {
            Schema::table('quivi_poi_pois', function ($table) {
                $table->dropIndex(self::INDEX);
            });
        }
    }

    protected function hasIndex()
    {
        return (bool) Db::select('SHOW INDEX FROM quivi_poi_pois WHERE Key_name = ?', [self::INDEX]);
    }
}
