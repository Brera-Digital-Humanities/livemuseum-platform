<?php namespace Quivi\Poi\Updates;

use Db;
use Winter\Storm\Database\Updates\Migration;

class PoiIdentifierIndexes extends Migration
{
    public function up()
    {
        // Slugs and codes can repeat in the imported data.
        Db::statement('ALTER TABLE quivi_poi_pois
            ADD INDEX quivi_poi_pois_slug_deleted_index (slug, deleted_at),
            ADD INDEX quivi_poi_pois_code_deleted_index (code, deleted_at),
            ALGORITHM=INPLACE, LOCK=NONE');
    }

    public function down()
    {
        Db::statement('ALTER TABLE quivi_poi_pois
            DROP INDEX quivi_poi_pois_slug_deleted_index,
            DROP INDEX quivi_poi_pois_code_deleted_index,
            ALGORITHM=INPLACE, LOCK=NONE');
    }
}
