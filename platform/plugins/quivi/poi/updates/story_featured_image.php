<?php namespace Quivi\Poi\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * Featured image of an editorial sheet ("immagine in evidenza", as on the old
 * blog): the image of cards and lists. Media library path; empty = the cover.
 */
class StoryFeaturedImage extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('quivi_poi_stories', 'featured_image')) {
            Schema::table('quivi_poi_stories', function ($table) {
                $table->string('featured_image', 512)->nullable()->after('cover_caption');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('quivi_poi_stories', 'featured_image')) {
            Schema::table('quivi_poi_stories', function ($table) {
                $table->dropColumn('featured_image');
            });
        }
    }
}
