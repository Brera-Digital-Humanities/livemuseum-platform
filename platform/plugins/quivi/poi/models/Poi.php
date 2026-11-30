<?php namespace Quivi\Poi\Models;

use Cache;
use Db;
use Illuminate\Support\Str;
use Model;

/**
 * Model
 */
class Poi extends Model
{
    use \Winter\Storm\Database\Traits\Validation;

    use \Winter\Storm\Database\Traits\SoftDelete;

    /**
     * Columns of the ft_poi_search FULLTEXT index: MATCH() must list exactly these.
     */
    const FULLTEXT_COLUMNS = ['title', 'city', 'province', 'region', 'category_app', 'fulladdress'];

    /**
     * Words shorter than innodb_ft_min_token_size are not in the FULLTEXT index.
     */
    const FULLTEXT_MIN_WORD = 3;

    /**
     * Option key used by the backend filters to select records with an empty value.
     */
    const FILTER_EMPTY = '__empty__';

    const FILTER_CACHE_TTL = 600;

    protected $dates = ['deleted_at'];


    /**
     * @var string The database table used by the model.
     */
    public $table = 'quivi_poi_pois';

    /**
     * @var array Validation rules
     */
    public $rules = [
        'social_links.*.url' => 'nullable|url',
        'related_links.*.url' => 'nullable|url',
        'external_links.*.url' => 'nullable|url',
    ];

    public $attributeNames = [
        'social_links.*.url' => 'URL del profilo social',
        'related_links.*.url' => 'URL del sito correlato',
        'external_links.*.url' => 'URL del collegamento esterno',
    ];

    /**
     * Links of the place ([{label|network, url}]), shown with the editorial sheet.
     */
    protected $jsonable = ['social_links', 'related_links', 'external_links'];

    public $hasOne = [
        // Editorial sheet (at most one per POI)
        'story' => [\Quivi\Poi\Models\Story::class],
    ];
    public $hasMany = [
        'comments' => [\Quivi\Poi\Models\Comment::class, 'key' => 'target_id', 'conditions' => "target_type = 'poi'"],
    ];
    public $attachOne = [
        'image' => ['System\Models\File', 'delete' => true],
    ];
    public $belongsTo = [
        // CSV import batch that created the POI (null for synced/app/manual POIs)
        'import' => [\Quivi\Poi\Models\PoiImport::class, 'key' => 'import_id'],
    ];

    public function getSchedaTypeOptions()
    {
        return [
            'base' => 'Base',
            'unlockable' => 'Unlockable',
            'livemuseum' => 'LiveMuseum',
            'community' => 'Community',
        ];
    }

    /**
     * Key used to recognise the same place across sources (Sync, CSV import):
     * slug of the title + coordinates rounded to 5 decimals (~1 m), or + city
     * when there are no coordinates. Null when it can't identify the place.
     */
    public static function makeDedupeKey($title, $lat, $lng, $city)
    {
        if (!$title) {
            return null;
        }

        $parts = [Str::slug($title)];
        if ($lat !== null && $lng !== null) {
            $parts[] = number_format((float) $lat, 5, '.', '');
            $parts[] = number_format((float) $lng, 5, '.', '');
        } elseif ($city) {
            $parts[] = Str::slug($city);
        } else {
            return null;
        }

        return substr(implode('|', $parts), 0, 255);
    }

    //
    // Data origin (backend form, tab "Origine dati")
    //

    const ORIGIN_CSV = 'csv';
    const ORIGIN_SYNC = 'sync';
    const ORIGIN_APP = 'app';
    const ORIGIN_BACKEND = 'backend';

    /**
     * How the POI was created:
     * - csv: CSV import from the backend (import_id, see PoiImport);
     * - app: proposed from the app (POST /api/v1/pois/create);
     * - sync: open data JSON files imported by `poi:sync` (source, source_file,
     *   one or more rows in quivi_poi_sources);
     * - backend: created by hand in the backend (no source).
     */
    public function getOriginType()
    {
        if ($this->import_id) {
            return self::ORIGIN_CSV;
        }

        if ($this->source === 'App' || $this->source_file === 'api/v1/pois/create') {
            return self::ORIGIN_APP;
        }

        if ($this->source || $this->source_file || $this->id_opendata) {
            return self::ORIGIN_SYNC;
        }

        return self::ORIGIN_BACKEND;
    }

    public static function originLabels()
    {
        return [
            self::ORIGIN_CSV => 'Importazione CSV',
            self::ORIGIN_SYNC => 'Sincronizzazione open data',
            self::ORIGIN_APP => 'Proposto dall\'app',
            self::ORIGIN_BACKEND => 'Inserito dal backend',
        ];
    }

    /**
     * Records of the open data files merged into this POI by `poi:sync`
     * (the same place can come from several files or sources).
     */
    public function getSyncRecords($limit = 20)
    {
        if (!$this->exists) {
            return collect();
        }

        return Db::table('quivi_poi_sources')
            ->where('poi_id', $this->id)
            ->orderBy('id')
            ->limit($limit)
            ->get(['source', 'source_file', 'uri', 'created_at', 'updated_at']);
    }

    public function countSyncRecords()
    {
        return $this->exists ? Db::table('quivi_poi_sources')->where('poi_id', $this->id)->count() : 0;
    }

    /**
     * Original record (raw_data) decoded, or null.
     */
    public function getRawDataArray()
    {
        $raw = $this->attributes['raw_data'] ?? null;
        $data = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($data) ? $data : null;
    }

    /**
     * Row of the CSV file the POI was imported from (header = row 1).
     */
    public function getCsvRow()
    {
        $data = $this->getRawDataArray();

        return isset($data['csv_row']) ? (int) $data['csv_row'] : null;
    }

    public function afterSave()
    {
        static::flushFilterOptionsCache();
    }

    public function afterDelete()
    {
        static::flushFilterOptionsCache();
    }

    //
    // Backend list search
    //

    /**
     * Search used by the backend list toolbar (controllers/pois/config_list.yaml).
     *
     * Words are matched as word prefixes through the ft_poi_search FULLTEXT index
     * and may appear in different columns ("duomo milano"). Words too short for the
     * index are applied as LIKE on top of the FULLTEXT result. When the index finds
     * nothing (e.g. a fragment in the middle of a word, like "uomo"), it falls back
     * to the standard Winter LIKE search on the searchable list columns.
     */
    public function scopeSearchBackend($query, $term, $columns = [])
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_slice(array_unique($words), 0, 10);

        $indexed = array_filter($words, function ($word) {
            return mb_strlen($word) >= self::FULLTEXT_MIN_WORD;
        });

        if (!$indexed) {
            return $query->searchWhere($term, $columns);
        }

        $against = implode(' ', array_map(function ($word) {
            return '+' . $word . '*';
        }, $indexed));

        $match = sprintf('MATCH(%s) AGAINST(? IN BOOLEAN MODE)', implode(', ', array_map(function ($column) {
            return $this->getTable() . '.' . $column;
        }, self::FULLTEXT_COLUMNS)));

        if (!Db::table($this->getTable())->whereRaw($match, [$against])->exists()) {
            return $query->searchWhere($term, $columns);
        }

        $query->whereRaw($match, [$against]);

        foreach (array_diff($words, $indexed) as $shortWord) {
            if (mb_strlen($shortWord) > 1) {
                $query->searchWhere($shortWord, $columns);
            }
        }

        return $query;
    }

    //
    // Backend list filters (controllers/pois/config_list.yaml)
    //

    public function getRegionFilterOptions()
    {
        return $this->distinctFilterOptions('region');
    }

    public function getProvinceFilterOptions($scopes = [])
    {
        return $this->distinctFilterOptions('province', [
            'region' => $this->selectedFilterValues($scopes, 'region'),
        ]);
    }

    public function getCityFilterOptions($scopes = [])
    {
        return $this->distinctFilterOptions('city', [
            'region'   => $this->selectedFilterValues($scopes, 'region'),
            'province' => $this->selectedFilterValues($scopes, 'province'),
        ]);
    }

    public function getCategoryFilterOptions()
    {
        return $this->distinctFilterOptions('category_app');
    }

    public function getTypeFilterOptions($scopes = [])
    {
        return $this->distinctFilterOptions('type', [
            'category_app' => $this->selectedFilterValues($scopes, 'category'),
        ]);
    }

    public function scopeFilterRegion($query, $values)
    {
        return static::applyFilterValues($query, $this->getTable() . '.region', $values);
    }

    public function scopeFilterProvince($query, $values)
    {
        return static::applyFilterValues($query, $this->getTable() . '.province', $values);
    }

    public function scopeFilterCity($query, $values)
    {
        return static::applyFilterValues($query, $this->getTable() . '.city', $values);
    }

    public function scopeFilterCategory($query, $values)
    {
        return static::applyFilterValues($query, $this->getTable() . '.category_app', $values);
    }

    public function scopeFilterType($query, $values)
    {
        return static::applyFilterValues($query, $this->getTable() . '.type', $values);
    }

    /**
     * POI picker of the editorial sheet form: POIs without a sheet, plus the
     * POI of the sheet being edited.
     */
    public function scopeWithoutStory($query, $story = null)
    {
        return $query->whereNotExists(function ($sub) use ($story) {
            $sub->select(Db::raw(1))
                ->from('quivi_poi_stories')
                ->whereColumn('quivi_poi_stories.poi_id', $this->getTable() . '.id');

            if ($story && $story->exists) {
                $sub->where('quivi_poi_stories.id', '<>', $story->id);
            }
        });
    }

    /**
     * Completed CSV imports (filter "Importazione"). Not cached: small table.
     */
    public function getImportFilterOptions()
    {
        return PoiImport::where('status', PoiImport::STATUS_COMPLETED)
            ->orderBy('id', 'desc')
            ->get()
            ->mapWithKeys(function ($import) {
                return [$import->id => $import->display_name];
            })
            ->all();
    }

    public function scopeFilterImport($query, $values)
    {
        return $query->whereIn($this->getTable() . '.import_id', array_map('intval', (array) $values));
    }

    public static function flushFilterOptionsCache()
    {
        Cache::forever('quivi.poi.filter_options.version', uniqid('', true));
    }

    /**
     * Distinct values of a column as [value => label], restricted by the values
     * selected in the parent filters. Cached: the queries scan up to the whole table.
     *
     * Soft-deleted rows are deliberately not excluded: "deleted_at IS NULL" makes
     * MySQL read every row instead of the poi_filter_* indexes (~1s vs ~50ms), and
     * a value only used by trashed POIs is harmless (it just matches nothing).
     */
    protected function distinctFilterOptions($column, array $parents = [])
    {
        $parents = array_filter($parents);
        $version = Cache::rememberForever('quivi.poi.filter_options.version', function () {
            return uniqid('', true);
        });
        $cacheKey = 'quivi.poi.filter_options.' . md5($version . $column . json_encode($parents));

        return Cache::remember($cacheKey, self::FILTER_CACHE_TTL, function () use ($column, $parents) {
            $query = Db::table($this->getTable());

            foreach ($parents as $parentColumn => $values) {
                static::applyFilterValues($query, $parentColumn, $values);
            }

            $options = [];
            foreach ($query->distinct()->orderBy($column)->pluck($column) as $value) {
                if ($value === null || trim($value) === '') {
                    $options = [self::FILTER_EMPTY => '— Non specificato —'] + $options;
                    continue;
                }
                $options[$value] = $value;
            }

            return $options;
        });
    }

    /**
     * @param array $scopes Filter scopes passed by the Filter widget to dependsOn option methods
     */
    protected function selectedFilterValues($scopes, $scopeName)
    {
        $scope = $scopes[$scopeName] ?? null;

        return $scope && is_array($scope->value) ? array_keys($scope->value) : [];
    }

    /**
     * Restricts $column to $values; FILTER_EMPTY selects NULL or empty values.
     * Works on both Eloquent and query builders.
     */
    protected static function applyFilterValues($query, $column, $values)
    {
        $values = array_map('strval', (array) $values);
        $includeEmpty = in_array(self::FILTER_EMPTY, $values, true);
        $values = array_values(array_diff($values, [self::FILTER_EMPTY]));

        if (!$values && !$includeEmpty) {
            return $query;
        }

        return $query->where(function ($q) use ($column, $values, $includeEmpty) {
            if ($values) {
                $q->whereIn($column, $values);
            }
            if ($includeEmpty) {
                $q->orWhereNull($column)->orWhere($column, '');
            }
        });
    }
}
