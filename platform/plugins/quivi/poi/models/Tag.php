<?php namespace Quivi\Poi\Models;

use Model;

/**
 * Tag of the editorial sheets (like the tags of the old blog). Created on the
 * fly from the "Tag" field of a sheet, managed in LiveMuseum > Schede
 * editoriali > Gestisci tag.
 */
class Tag extends Model
{
    use \Winter\Storm\Database\Traits\Validation;
    use \Winter\Storm\Database\Traits\Sluggable;

    public $table = 'quivi_poi_tags';

    protected $fillable = ['name'];

    protected $slugs = ['slug' => 'name'];

    public $rules = [
        // unique is case-insensitive (collation): "parma" clashes with "Parma"
        'name' => 'required|max:255|unique:quivi_poi_tags',
        'slug' => ['max:255', 'regex:/^[a-z0-9-]+$/', 'unique:quivi_poi_tags'],
    ];

    public $attributeNames = [
        'name' => 'Nome del tag',
        'slug' => 'Slug',
    ];

    public $customMessages = [
        'name.unique' => 'Il tag ":input" esiste già (anche con maiuscole diverse): sceglilo dai suggerimenti.',
        'slug.regex' => 'Lo slug può contenere solo lettere minuscole, numeri e trattini.',
    ];

    public $belongsToMany = [
        'stories' => [Story::class, 'table' => 'quivi_poi_stories_tags', 'key' => 'tag_id', 'otherKey' => 'story_id'],
    ];

    /**
     * @var array POIs whose published sheet uses this tag, collected before a delete
     */
    protected $publishedPoiIds = [];

    public function beforeSave()
    {
        $this->name = trim((string) $this->name);

        if (!$this->slug) {
            $this->slugAttributes();
        }
    }

    /**
     * Renaming a tag changes the "story" returned by the API.
     */
    public function afterUpdate()
    {
        if ($this->wasChanged(['name', 'slug'])) {
            Story::touchPois($this->publishedStoryPoiIds());
        }
    }

    public function beforeDelete()
    {
        $this->publishedPoiIds = $this->publishedStoryPoiIds();
    }

    public function afterDelete()
    {
        Story::touchPois($this->publishedPoiIds);
    }

    protected function publishedStoryPoiIds()
    {
        return $this->stories()->where('is_published', true)->pluck('poi_id')->all();
    }
}
