<?php namespace Quivi\Poi\Updates;

use Db;
use Winter\Storm\Database\Updates\Migration;

/**
 * A sheet may have no POI (e.g. blog posts about places that are not among the
 * POIs): it stays in the backend and is not visible in the app until a POI is
 * chosen. Still at most one sheet per POI (unique index, NULLs allowed).
 */
class StoriesPoiOptional extends Migration
{
    public function up()
    {
        Db::statement('ALTER TABLE quivi_poi_stories MODIFY poi_id INT UNSIGNED NULL');
    }

    public function down()
    {
        // Only possible when every sheet has a POI again
        if (!Db::table('quivi_poi_stories')->whereNull('poi_id')->exists()) {
            Db::statement('ALTER TABLE quivi_poi_stories MODIFY poi_id INT UNSIGNED NOT NULL');
        }
    }
}
