<?php namespace Quivi\Poi\Updates;

use Db;
use Quivi\Poi\Models\Story;
use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * - POIs with a published editorial sheet become "Valorizzata" (Story keeps them
 *   updated from now on);
 * - index for the filter on the POIs added by the users (Poi::userPoiIds()).
 */
class PoiSchedaAndOrigin extends Migration
{
    const INDEX = 'poi_filter_origin_index';

    public function up()
    {
        if (!$this->hasIndex()) {
            Schema::table('quivi_poi_pois', function ($table) {
                $table->index(['source', 'import_id'], self::INDEX);
            });
        }

        Story::syncSchedaType(Db::table('quivi_poi_stories')->whereNotNull('poi_id')->pluck('poi_id')->all());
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
