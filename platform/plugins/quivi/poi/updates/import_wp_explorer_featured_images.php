<?php namespace Quivi\Poi\Updates;

use Db;
use Quivi\Poi\Models\Story;
use Winter\Storm\Database\Updates\Migration;

/**
 * Featured images ("immagine in evidenza") of the sheets imported from the
 * WordPress blog (1.0.25), from updates/data/wp_explorer_stories.json. The images
 * are already in the media library (shared S3 bucket, media/stories/<slug>/).
 *
 * Only sheets still without a featured image get one, so choices made in the
 * backend are kept. The sheets' updated_at is not changed; the POIs of published
 * sheets get story_updated_at, as their API "story" changes.
 */
class ImportWpExplorerFeaturedImages extends Migration
{
    const DATA_FILE = 'data/wp_explorer_stories.json';

    public function up()
    {
        $poiIds = [];

        foreach ($this->featuredImages() as $wpId => $path) {
            $story = Db::table('quivi_poi_stories')->where('legacy_wp_id', $wpId)->first();
            if (!$story || trim((string) $story->featured_image) !== '') {
                continue;
            }

            Db::table('quivi_poi_stories')->where('id', $story->id)->update(['featured_image' => $path]);
            if ($story->is_published && $story->poi_id) {
                $poiIds[] = $story->poi_id;
            }
        }

        Story::touchPois($poiIds);
    }

    public function down()
    {
        // Only the values this migration wrote
        foreach ($this->featuredImages() as $wpId => $path) {
            Db::table('quivi_poi_stories')
                ->where('legacy_wp_id', $wpId)
                ->where('featured_image', $path)
                ->update(['featured_image' => null]);
        }
    }

    /**
     * @return array WordPress post id => media path
     */
    protected function featuredImages()
    {
        $data = json_decode(file_get_contents(__DIR__ . '/' . self::DATA_FILE), true);
        $images = [];

        foreach ($data['stories'] as $item) {
            if (!empty($item['featured_image'])) {
                $images[$item['wp_id']] = $item['featured_image'];
            }
        }

        return $images;
    }
}
