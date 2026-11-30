<?php namespace Quivi\Poi\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * Tags of the editorial sheets (Quivi\Poi\Models\Tag), as on the old blog:
 * name + slug, many-to-many with stories.
 */
class StoryTagsSchema extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('quivi_poi_tags')) {
            Schema::create('quivi_poi_tags', function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id')->unsigned();
                // Unique with the case-insensitive collation: "Parma" = "parma"
                $table->string('name', 255)->unique();
                $table->string('slug', 255)->unique();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('quivi_poi_stories_tags')) {
            Schema::create('quivi_poi_stories_tags', function ($table) {
                $table->engine = 'InnoDB';
                $table->integer('story_id')->unsigned();
                $table->integer('tag_id')->unsigned();
                $table->primary(['story_id', 'tag_id']);
                $table->index('tag_id');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('quivi_poi_stories_tags');
        Schema::dropIfExists('quivi_poi_tags');
    }
}
