<?php namespace Quivi\Poi\Models;

use Carbon\Carbon;
use Db;
use Model;
use Quivi\Poi\Classes\PoiCategories;
use Schema;
use Validator;
use Winter\Storm\Exception\ApplicationException;

/**
 * A POI proposed by a user (API: /api/v1/pois/create and /api/v1/pois/submissions,
 * backend: LiveMuseum > Proposte utenti).
 *
 *   draft ──submit──> pending ──approve──> approved (the POI is created)
 *     ^                  └─────reject────> rejected
 *     └──────────── the user edits it ────────┘
 *
 * Kept out of quivi_poi_pois on purpose: that table feeds search, map, lists and the
 * backend, so what is not approved can't show up in any of them.
 */
class PoiSubmission extends Model
{
    use \Winter\Storm\Database\Traits\Validation;

    const STATUS_DRAFT = 'draft';
    const STATUS_PENDING = 'pending';
    const STATUS_APPROVED = 'approved';
    const STATUS_REJECTED = 'rejected';

    /**
     * What the user fills in: column (same name in the API) => rule.
     */
    const FIELD_RULES = [
        'title' => 'string|between:2,255',
        'category' => 'string',
        'scheda_type' => 'string',
        'lat' => 'numeric|between:-90,90',
        'lng' => 'numeric|between:-180,180',
        'descr' => 'string|max:10000',
        'image_url' => 'string|max:2048',
        'fulladdress' => 'string|max:255',
        'address' => 'string|max:255',
        'city' => 'string|max:255',
        'province' => 'string|max:255',
        'region' => 'string|max:255',
        'zipcode' => 'string|max:45',
        'phone' => 'string|max:255',
        'email' => 'string|max:255',
        'website' => 'string|max:512',
        'tickets_info' => 'string|max:10000',
        'booking_info' => 'string|max:10000',
        'source_url' => 'url|max:512',
        'license' => 'string|max:255',
    ];

    /**
     * Needed to send the proposal, not to save a draft.
     */
    const REQUIRED_FIELDS = ['title', 'category', 'lat', 'lng'];

    public $table = 'quivi_poi_submissions';

    protected $dates = ['submitted_at', 'reviewed_at'];

    public $rules = [];

    public $attributeNames = [
        'title' => 'Titolo',
        'category' => 'Categoria',
        'lat' => 'Latitudine',
        'lng' => 'Longitudine',
        'source_url' => 'URL della fonte',
    ];

    public $belongsTo = [
        'user' => [\Winter\User\Models\User::class],
        'poi' => [Poi::class],
        'reviewed_by' => [\Backend\Models\User::class, 'key' => 'reviewed_by_id'],
    ];

    /**
     * @param bool $complete Whether the required fields must be there
     */
    public static function fieldRules($complete)
    {
        $rules = [];

        foreach (self::FIELD_RULES as $field => $rule) {
            $required = $complete && in_array($field, self::REQUIRED_FIELDS, true);
            $rules[$field] = ($required ? 'required|' : 'nullable|') . $rule;
        }

        $rules['category'] .= '|in:' . implode(',', PoiCategories::names());
        $rules['scheda_type'] .= '|in:' . implode(',', array_keys(Poi::assignableSchedaTypes()));

        return $rules;
    }

    public function beforeValidate()
    {
        $this->rules = static::fieldRules($this->status !== self::STATUS_DRAFT);
    }

    public static function statusLabels()
    {
        return [
            self::STATUS_DRAFT => 'Bozza',
            self::STATUS_PENDING => 'In revisione',
            self::STATUS_APPROVED => 'Approvata',
            self::STATUS_REJECTED => 'Rifiutata',
        ];
    }

    public function getStatusLabelAttribute()
    {
        return static::statusLabels()[$this->status] ?? $this->status;
    }

    /**
     * Backend filter: drafts are never shown there.
     */
    public function getStatusFilterOptions()
    {
        return array_diff_key(static::statusLabels(), [self::STATUS_DRAFT => true]);
    }

    public function getCategoryOptions()
    {
        return array_combine(PoiCategories::names(), PoiCategories::names());
    }

    public function getSchedaTypeOptions()
    {
        return Poi::assignableSchedaTypes();
    }

    /**
     * What the backend can see: everything the user has sent.
     */
    public function scopeSent($query)
    {
        return $query->where('status', '<>', self::STATUS_DRAFT);
    }

    /**
     * Counter of the backend menu. The check on the table keeps the backend working
     * between the deploy of the code and the migration.
     */
    public static function countPending()
    {
        return Schema::hasTable('quivi_poi_submissions')
            ? static::where('status', self::STATUS_PENDING)->count()
            : 0;
    }

    public function isPending()
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isEditableByUser()
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }

    /**
     * Saves the changes of the user. A rejected proposal becomes a draft again: it goes
     * back to the backend only when the user sends it.
     */
    public function updateByUser(array $fields)
    {
        $this->forceFill(array_intersect_key($fields, self::FIELD_RULES));
        $this->status = self::STATUS_DRAFT;
        $this->save();
    }

    /**
     * Errors that prevent sending the proposal, or null.
     */
    public function submitErrors()
    {
        $validator = Validator::make(
            array_intersect_key($this->attributes, self::FIELD_RULES),
            static::fieldRules(true)
        );

        return $validator->fails() ? $validator->errors() : null;
    }

    public function submit()
    {
        $this->status = self::STATUS_PENDING;
        $this->submitted_at = Carbon::now();
        $this->reviewed_at = null;
        $this->reviewed_by_id = null;
        $this->rejection_reason = null;
        $this->save();
    }

    /**
     * Id of the POI that already describes this place (same title and position), or null.
     */
    public function findDuplicatePoiId()
    {
        // Key written by the API before the review existed
        $legacyKey = sha1(strtolower($this->title) . '|' . (float) $this->lat . '|' . (float) $this->lng . '|' . strtolower((string) $this->city));

        $id = Db::table('quivi_poi_pois')
            ->whereIn('dedupe_key', array_filter([$this->makeDedupeKey(), $legacyKey]))
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->value('id');

        return $id ? (int) $id : null;
    }

    protected function makeDedupeKey()
    {
        return Poi::makeDedupeKey($this->title, $this->lat, $this->lng, $this->city);
    }

    /**
     * Creates the POI. From now on it is public.
     */
    public function approve($backendUserId)
    {
        return Db::transaction(function () use ($backendUserId) {
            $this->lockPending();

            if ($duplicateId = $this->findDuplicatePoiId()) {
                throw new ApplicationException(sprintf(
                    'Esiste già un POI con lo stesso titolo e la stessa posizione (ID %d).',
                    $duplicateId
                ));
            }

            $poi = $this->makePoi();
            $poi->save();

            $this->poi_id = $poi->id;
            $this->rejection_reason = null;
            $this->closeReview(self::STATUS_APPROVED, $backendUserId);

            return $poi;
        });
    }

    public function reject($reason, $backendUserId)
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new ApplicationException('Scrivi il motivo del rifiuto: l\'utente lo vede nell\'app.');
        }

        Db::transaction(function () use ($reason, $backendUserId) {
            $this->lockPending();
            $this->rejection_reason = $reason;
            $this->closeReview(self::STATUS_REJECTED, $backendUserId);
        });
    }

    /**
     * Two reviewers on the same proposal: only the first one counts.
     */
    protected function lockPending()
    {
        $status = Db::table($this->table)->where('id', $this->id)->lockForUpdate()->value('status');

        if ($status !== self::STATUS_PENDING) {
            throw new ApplicationException('La proposta non è più in revisione: ricarica la pagina.');
        }
    }

    protected function closeReview($status, $backendUserId)
    {
        $this->status = $status;
        $this->reviewed_at = Carbon::now();
        $this->reviewed_by_id = $backendUserId;
        $this->save();
    }

    protected function makePoi()
    {
        $slug = Poi::uniqueSlug($this->title);
        $fields = array_intersect_key($this->attributes, self::FIELD_RULES);

        $poi = new Poi;
        $poi->forceFill(array_diff_key($fields, ['category' => true]));
        $poi->category_app = $this->category;
        $poi->type = $this->category;
        $poi->slug = $slug;
        $poi->code = $slug;
        $poi->fulladdress = $this->fulladdress
            ?: (implode(' - ', array_filter([$this->address, $this->city, $this->province, $this->region])) ?: null);
        $poi->location = Db::raw(sprintf('ST_SRID(POINT(%F, %F), 4326)', $this->lng, $this->lat));
        // Both values tell that the POI comes from the app: see Poi::getOriginType()
        $poi->source = Poi::SOURCE_APP;
        $poi->source_file = 'api/v1/pois/create';
        $poi->dedupe_key = $this->makeDedupeKey();
        $poi->raw_data = json_encode(['submission_id' => $this->id] + $fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $poi->imported_at = Carbon::now();

        return $poi;
    }
}
