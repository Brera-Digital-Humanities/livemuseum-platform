<?php namespace Quivi\Poi\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * Editorial sheets (Quivi\Poi\Models\Story, at most one per POI) and the POI
 * "place data" that the old blog posts kept in the article: links, social
 * profiles and visit information.
 */
class StoriesSchema extends Migration
{
    const POI_TABLE = 'quivi_poi_pois';

    /**
     * New POI columns, nullable: MySQL adds them instantly (no table rebuild).
     */
    const POI_COLUMNS = [
        'social_links' => 'json',
        'related_links' => 'json',
        'external_links' => 'json',
        'opening_days_info' => 'text',
        'opening_hours_info' => 'text',
        'guided_tour_info' => 'text',
    ];

    public function up()
    {
        if (!Schema::hasTable('quivi_poi_stories')) {
            Schema::create('quivi_poi_stories', function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id')->unsigned();
                $table->integer('poi_id')->unsigned()->unique();
                $table->string('title', 255);
                $table->string('slug', 255)->unique();
                $table->string('author', 255)->nullable();
                $table->text('abstract')->nullable();
                // Media library paths (S3 "media" disk)
                $table->string('cover_image', 512)->nullable();
                $table->text('cover_caption')->nullable();
                // Blocks: [{"_group": "paragraph", ...}], see models/story/blocks.yaml
                $table->mediumText('content')->nullable();
                $table->text('sources')->nullable();
                $table->text('photo_sources')->nullable();
                $table->boolean('is_published')->default(false)->index();
                $table->timestamp('published_at')->nullable();
                // Origin of content migrated from the WordPress blog
                $table->integer('legacy_wp_id')->unsigned()->nullable()->unique();
                $table->string('legacy_url', 512)->nullable();
                $table->timestamps();
            });
        }

        Schema::table(self::POI_TABLE, function ($table) {
            $after = 'booking_info';
            foreach (self::POI_COLUMNS as $column => $type) {
                if (!Schema::hasColumn(self::POI_TABLE, $column)) {
                    $table->{$type}($column)->nullable()->after($after);
                }
                $after = $column;
            }
        });
    }

    public function down()
    {
        Schema::table(self::POI_TABLE, function ($table) {
            foreach (array_keys(self::POI_COLUMNS) as $column) {
                if (Schema::hasColumn(self::POI_TABLE, $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('quivi_poi_stories');
    }
}
