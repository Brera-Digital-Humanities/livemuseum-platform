<?php namespace Quivi\Poi\Updates;

use Db;
use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * quivi_poi_pois.story_updated_at: last change of the POI's editorial sheet as
 * seen by the API (publish, edit while published, unpublish, delete), so clients
 * can tell from any POI object whether to reload the detail.
 *
 * Kept up to date by Quivi\Poi\Models\Story (afterSave/afterDelete), not by a
 * MySQL trigger: with binary logging on, CREATE TRIGGER needs SUPER, which the
 * application user doesn't have.
 */
class PoiStoryUpdatedAt extends Migration
{
    const POI_TABLE = 'quivi_poi_pois';

    public function up()
    {
        if (!Schema::hasColumn(self::POI_TABLE, 'story_updated_at')) {
            Schema::table(self::POI_TABLE, function ($table) {
                $table->timestamp('story_updated_at')->nullable()->after('updated_at');
            });
        }

        // Sheets published before this column existed
        Db::statement(
            'UPDATE ' . self::POI_TABLE . ' p JOIN quivi_poi_stories s ON s.poi_id = p.id'
            . ' SET p.story_updated_at = s.updated_at WHERE s.is_published = 1'
        );
    }

    public function down()
    {
        if (Schema::hasColumn(self::POI_TABLE, 'story_updated_at')) {
            Schema::table(self::POI_TABLE, function ($table) {
                $table->dropColumn('story_updated_at');
            });
        }
    }
}
