<?php namespace Quivi\Poi\Models;

use Carbon\Carbon;
use Db;
use Model;
use System\Classes\MediaLibrary;
use Yaml;

/**
 * Editorial sheet of a POI ("scheda editoriale"): the articles of the old
 * WordPress blog, category Explorer. A POI has at most one.
 *
 * The body is a list of blocks (content), whose types are defined in
 * models/story/blocks.yaml. Place data (links, address, map, opening times)
 * stays on the POI.
 */
class Story extends Model
{
    use \Winter\Storm\Database\Traits\Validation;
    use \Winter\Storm\Database\Traits\Sluggable;

    public $table = 'quivi_poi_stories';

    protected $jsonable = ['content', 'sources', 'photo_sources'];

    protected $dates = ['published_at'];

    protected $slugs = ['slug' => 'title'];

    /**
     * @var array|null Parsed models/story/blocks.yaml
     */
    protected static $blockDefinitions = null;

    protected $casts = [
        'is_published' => 'boolean',
    ];

    public $rules = [
        // Optional: a sheet without POI stays in the backend, not visible in the app
        'poi_id' => 'nullable|unique:quivi_poi_stories,poi_id',
        'title' => 'required|max:255',
        'slug' => ['max:255', 'regex:/^[a-z0-9-]+$/', 'unique:quivi_poi_stories'],
        'author' => 'max:255',
        'sources.*.url' => 'nullable|url',
        'photo_sources.*.url' => 'nullable|url',
        'content.*.images.*.credit_url' => 'nullable|url',
    ];

    public $attributeNames = [
        'poi_id' => 'POI',
        'title' => 'Titolo',
        'slug' => 'Slug',
        'author' => 'Autore',
        'sources.*.url' => 'URL della fonte',
        'photo_sources.*.url' => 'URL della fonte fotografica',
        'content.*.images.*.credit_url' => 'Link del credit (galleria)',
    ];

    public $customMessages = [
        'poi_id.unique' => 'Questo POI ha già una scheda editoriale: ogni POI può averne una sola.',
        'slug.regex' => 'Lo slug può contenere solo lettere minuscole, numeri e trattini.',
    ];

    public $belongsTo = [
        'poi' => [Poi::class],
    ];

    public $belongsToMany = [
        'tags' => [Tag::class, 'table' => 'quivi_poi_stories_tags', 'key' => 'story_id', 'otherKey' => 'tag_id', 'order' => 'name'],
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        // Tags are saved through the pivot table, after the sheet itself: a change
        // of tags alone doesn't touch the sheet's columns, so afterSave misses it.
        $touchOnTags = function ($relationName) {
            if ($relationName === 'tags' && $this->is_published) {
                static::touchPois([$this->poi_id]);
            }
        };
        $this->bindEvent('model.relation.afterAttach', $touchOnTags);
        $this->bindEvent('model.relation.afterDetach', $touchOnTags);
    }

    public function beforeSave()
    {
        if (!$this->slug) {
            $this->slugAttributes();
        }

        if ($this->is_published && !$this->published_at) {
            $this->published_at = Carbon::now();
        }
    }

    /**
     * Updates quivi_poi_pois.story_updated_at when the change is visible in the
     * API (the "story" of the POI detail): edits of a draft are not.
     */
    public function afterSave()
    {
        if (!$this->wasRecentlyCreated && !$this->wasChanged()) {
            return; // saved without changes
        }

        $wasPublished = (bool) $this->getOriginal('is_published');
        if (!$this->is_published && !$wasPublished) {
            return;
        }

        $poiIds = [$this->poi_id];

        // Moved to another POI: the old one loses its sheet
        $oldPoiId = $this->getOriginal('poi_id');
        if ($wasPublished && $oldPoiId && (int) $oldPoiId !== (int) $this->poi_id) {
            $poiIds[] = $oldPoiId;
        }

        static::touchPois($poiIds);
        static::syncSchedaType($poiIds);
    }

    public function afterDelete()
    {
        if ($this->is_published) {
            static::touchPois([$this->poi_id]);
            static::syncSchedaType([$this->poi_id]);
        }
    }

    /**
     * "Valorizzata" for the POIs with a published sheet, back to "Base" for the ones that
     * no longer have it. Drafts don't count: the app doesn't show them.
     */
    public static function syncSchedaType(array $poiIds)
    {
        $poiIds = array_filter(array_map('intval', $poiIds));
        $published = Db::table('quivi_poi_stories')
            ->whereIn('poi_id', $poiIds)
            ->where('is_published', true)
            ->pluck('poi_id')
            ->all();

        Db::table('quivi_poi_pois')
            ->whereIn('id', $published)
            ->update(['scheda_type' => Poi::SCHEDA_ENHANCED]);

        Db::table('quivi_poi_pois')
            ->whereIn('id', array_diff($poiIds, $published))
            ->where('scheda_type', Poi::SCHEDA_ENHANCED)
            ->update(['scheda_type' => Poi::SCHEDA_BASE]);
    }

    /**
     * Sets quivi_poi_pois.story_updated_at to now. Query builder on purpose:
     * saving the Poi model would also change its updated_at and run its validation.
     */
    public static function touchPois(array $poiIds)
    {
        $poiIds = array_values(array_unique(array_filter(array_map('intval', $poiIds))));

        if ($poiIds) {
            Db::table('quivi_poi_pois')->whereIn('id', $poiIds)->update(['story_updated_at' => Carbon::now()]);
        }
    }

    /**
     * Block type definitions (models/story/blocks.yaml), code => config.
     */
    public static function blockDefinitions()
    {
        if (static::$blockDefinitions === null) {
            static::$blockDefinitions = Yaml::parseFile(plugins_path('quivi/poi/models/story/blocks.yaml')) ?: [];
        }

        return static::$blockDefinitions;
    }

    /**
     * Block types for the picker of the "content" repeater (code => name).
     */
    public static function blockTypes()
    {
        return array_map(function ($definition) {
            return $definition['name'] ?? '';
        }, static::blockDefinitions());
    }

    //
    // API (GET /api/v1/pois/{id|slug}/view, "story")
    //

    /**
     * Sheet as returned by the API (drafts only in preview). Blocks are {"type": code, ...fields};
     * the shape of each block follows its fields in blocks.yaml.
     */
    public function toApiArray()
    {
        return [
            'id' => (int) $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'author' => static::apiText($this->author),
            'abstract' => static::apiText($this->abstract),
            'cover_image_url' => static::mediaUrl($this->cover_image),
            'cover_caption' => static::apiText($this->cover_caption),
            // Image of cards and lists; the cover when no featured image is set
            'featured_image_url' => static::mediaUrl($this->featured_image ?: $this->cover_image),
            'tags' => $this->tags->map(function ($tag) {
                return ['name' => $tag->name, 'slug' => $tag->slug];
            })->values()->all(),
            'blocks' => static::apiBlocks($this->content),
            'sources' => static::apiLinks($this->sources),
            'photo_sources' => static::apiLinks($this->photo_sources),
            'is_published' => (bool) $this->is_published,
            'published_at' => $this->published_at ? $this->published_at->format('c') : null,
            'updated_at' => $this->updated_at ? $this->updated_at->format('c') : null,
        ];
    }

    /**
     * Blocks of unknown types (removed from blocks.yaml) are left out.
     */
    public static function apiBlocks($blocks)
    {
        $definitions = static::blockDefinitions();
        $result = [];

        foreach ((array) $blocks as $block) {
            $type = is_array($block) ? ($block['_group'] ?? null) : null;
            if (!$type || !isset($definitions[$type])) {
                continue;
            }

            $result[] = ['type' => $type] + static::apiFields($block, $definitions[$type]['fields'] ?? []);
        }

        return $result;
    }

    /**
     * Values of $data for the fields defined in $fields:
     * - mediafinder "x" becomes "x_url", the absolute URL of the media file;
     * - repeater becomes a list of objects, recursively, without empty rows;
     * - options with numeric keys (e.g. gallery columns) become integers;
     * - empty strings become null; richeditor fields stay HTML.
     */
    protected static function apiFields(array $data, array $fields)
    {
        $result = [];

        foreach ($fields as $name => $config) {
            $value = $data[$name] ?? null;
            $type = $config['type'] ?? 'text';

            if ($type === 'mediafinder') {
                $result[$name . '_url'] = static::mediaUrl($value);
            }
            elseif ($type === 'repeater') {
                // Rows left empty in the backend (e.g. a gallery image never chosen) are dropped.
                $itemFields = $config['form']['fields'] ?? [];
                $items = array_map(function ($item) use ($itemFields) {
                    return static::apiFields((array) $item, $itemFields);
                }, is_array($value) ? $value : []);
                $result[$name] = array_values(array_filter($items, function ($item) {
                    return (bool) array_filter($item, function ($v) {
                        return $v !== null && $v !== [];
                    });
                }));
            }
            elseif (isset($config['options']) && is_array($config['options'])
                && array_filter(array_keys($config['options']), 'is_numeric') === array_keys($config['options'])
                && is_numeric($value)
            ) {
                $result[$name] = (int) $value;
            }
            else {
                $result[$name] = static::apiText($value);
            }
        }

        return $result;
    }

    /**
     * [{label, url}] without empty rows. A source may have no URL (e.g. a book,
     * or a photographer's name).
     */
    public static function apiLinks($links)
    {
        $result = [];

        foreach ((array) $links as $link) {
            $label = static::apiText($link['label'] ?? null);
            $url = static::apiText($link['url'] ?? null);
            if ($label || $url) {
                $result[] = ['label' => $label, 'url' => $url];
            }
        }

        return $result;
    }

    /**
     * Absolute URL of a media library path (S3 "media" disk), null if empty.
     */
    public static function mediaUrl($path)
    {
        $path = static::apiText($path);
        if (!$path) {
            return null;
        }

        try {
            return MediaLibrary::url($path);
        }
        catch (\Throwable $e) {
            return null;
        }
    }

    protected static function apiText($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    public function getBlockCountAttribute()
    {
        return is_array($this->content) ? count($this->content) : 0;
    }
}
