<?php namespace Quivi\Poi\Models;

use Carbon\Carbon;
use Db;
use File as Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Model;
use Schema;
use System\Models\File;
use Winter\Storm\Exception\ApplicationException;

/**
 * A CSV import batch (backend: LiveMuseum > Importazioni CSV).
 *
 * Every POI created by a batch has quivi_poi_pois.import_id = id, so the batch can
 * be rolled back (POIs physically removed) and the stored CSV re-imported later.
 * Imports only ever insert new POIs: see Quivi\Poi\Classes\PoiCsvImporter.
 *
 * The original CSV is kept in storage/app/poi-imports/{id}/ on the local disk,
 * not as a Winter attachment: attachments go to the S3 "uploads" disk, where
 * protected (non-public) files can't be written.
 */
class PoiImport extends Model
{
    use \Winter\Storm\Database\Traits\Validation;

    const STATUS_RUNNING = 'running';
    const STATUS_COMPLETED = 'completed';
    const STATUS_FAILED = 'failed';
    const STATUS_ROLLED_BACK = 'rolled_back';

    const STORAGE_DIR = 'app/poi-imports';

    /**
     * Max size of the uploaded CSV, in KB (also limited by upload_max_filesize).
     */
    const MAX_FILE_KB = 51200;

    const DELIMITERS = [
        'auto' => null,
        'semicolon' => ';',
        'comma' => ',',
        'tab' => "\t",
    ];

    public $table = 'quivi_poi_imports';

    protected $jsonable = ['ignored_columns', 'log'];

    protected $dates = ['started_at', 'finished_at', 'rolled_back_at'];

    public $rules = [
        'source' => 'required|max:255',
        'delimiter' => 'required|in:auto,semicolon,comma,tab',
    ];

    public $attributeNames = [
        'source' => 'Fonte',
        'delimiter' => 'Separatore',
    ];

    public $belongsTo = [
        'backend_user' => [\Backend\Models\User::class],
        'rolled_back_by' => [\Backend\Models\User::class, 'key' => 'rolled_back_by_id'],
        'reimport_of' => [self::class, 'key' => 'reimport_of_id'],
    ];

    public $hasMany = [
        'pois' => [Poi::class, 'key' => 'import_id'],
    ];

    public function getDelimiterOptions()
    {
        return [
            'auto' => 'Rilevamento automatico',
            'semicolon' => 'Punto e virgola ( ; )',
            'comma' => 'Virgola ( , )',
            'tab' => 'Tabulazione',
        ];
    }

    public static function statusLabels()
    {
        return [
            self::STATUS_RUNNING => 'In corso / interrotta',
            self::STATUS_COMPLETED => 'Completata',
            self::STATUS_FAILED => 'Fallita',
            self::STATUS_ROLLED_BACK => 'Annullata (rollback)',
        ];
    }

    public function getStatusLabelAttribute()
    {
        return static::statusLabels()[$this->status] ?? $this->status;
    }

    public function getDelimiterCharacter()
    {
        return self::DELIMITERS[$this->delimiter] ?? null;
    }

    /**
     * Label used in the POI list "Importazione" filter and in messages.
     */
    public function getDisplayNameAttribute()
    {
        $date = $this->created_at ? $this->created_at->format('d/m/Y H:i') : '';

        return sprintf('#%d · %s · %s', $this->id, $this->source, $date);
    }

    //
    // Original CSV file
    //

    /**
     * Copies the CSV into this batch's folder. The batch must be saved (id).
     */
    public function storeFile($sourcePath, $originalName)
    {
        $originalName = basename(str_replace('\\', '/', (string) $originalName)) ?: 'import.csv';
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) ?: 'csv';
        $storedName = (Str::slug(pathinfo($originalName, PATHINFO_FILENAME)) ?: 'import') . '.' . $extension;
        $relativePath = $this->id . '/' . $storedName;
        $absolutePath = static::storageRoot() . '/' . $relativePath;

        Filesystem::makeDirectory(dirname($absolutePath), 0755, true, true);
        if (!Filesystem::copy($sourcePath, $absolutePath)) {
            throw new ApplicationException('Impossibile salvare il file CSV sul server.');
        }

        $this->file_name = mb_substr($originalName, 0, 255);
        $this->file_path = $relativePath;
        $this->forceSave();
    }

    public function storeUploadedFile(UploadedFile $file)
    {
        $this->storeFile($file->getRealPath(), $file->getClientOriginalName());
    }

    public function getFileLocalPath()
    {
        return $this->file_path ? static::storageRoot() . '/' . $this->file_path : null;
    }

    public function hasStoredFile()
    {
        $path = $this->getFileLocalPath();

        return $path && is_file($path);
    }

    public static function storageRoot()
    {
        return storage_path(self::STORAGE_DIR);
    }

    public function beforeDelete()
    {
        // Batches are the import history: they are rolled back, never deleted.
        throw new ApplicationException('Le importazioni non si eliminano: usa il rollback.');
    }

    //
    // Rollback
    //

    public function canRollback()
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function canReimport()
    {
        return in_array($this->status, [self::STATUS_ROLLED_BACK, self::STATUS_FAILED, self::STATUS_RUNNING], true)
            && $this->hasStoredFile();
    }

    /**
     * POIs of this batch still in the database (including soft-deleted ones).
     */
    public function poisQuery()
    {
        return Db::table('quivi_poi_pois')->where('import_id', $this->id);
    }

    /**
     * POIs edited after the import (backend form or later sync): a rollback loses
     * those edits too.
     */
    public function countModifiedPois()
    {
        return $this->poisQuery()->whereColumn('updated_at', '>', 'imported_at')->count();
    }

    /**
     * Content linked to the POIs of this batch (by app users, or editorial
     * sheets). A rollback would orphan it, so it blocks the rollback: [label => count].
     */
    public function rollbackBlockers()
    {
        $checks = [
            'commenti/recensioni' => ['quivi_poi_comments', 'target_id', "target_type = 'poi'"],
            'bookmark' => ['quivi_poi_bookmarks', 'target_id', "target_type = 'poi'"],
            'foto degli utenti' => ['quivi_poi_pictures', 'poi_id', null],
            'tappe di itinerari' => ['quivi_poi_itinerary_stops', 'poi_id', null],
            'schede editoriali' => ['quivi_poi_stories', 'poi_id', null],
        ];

        $blockers = [];

        foreach ($checks as $label => [$table, $column, $condition]) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $query = Db::table($table . ' as linked')
                ->join('quivi_poi_pois as poi', 'poi.id', '=', 'linked.' . $column)
                ->where('poi.import_id', $this->id);

            if ($condition) {
                $query->whereRaw('linked.' . $condition);
            }

            if (Schema::hasColumn($table, 'deleted_at')) {
                $query->whereNull('linked.deleted_at');
            }

            if ($count = $query->count()) {
                $blockers[$label] = $count;
            }
        }

        return $blockers;
    }

    /**
     * Physically removes every POI created by this batch, so the same rows can be
     * imported again later (soft-deleted rows would still hold their id_opendata).
     */
    public function rollback($user = null)
    {
        if (!$this->canRollback()) {
            throw new ApplicationException('Si può annullare solo un\'importazione completata.');
        }

        if ($blockers = $this->rollbackBlockers()) {
            $parts = [];
            foreach ($blockers as $label => $count) {
                $parts[] = $count . ' ' . $label;
            }

            throw new ApplicationException(
                'Rollback non possibile: ai POI di questa importazione sono collegati contenuti degli utenti ('
                . implode(', ', $parts) . '). Rimuovili prima, oppure elimina i singoli POI.'
            );
        }

        $poiMorph = (new Poi)->getMorphClass();
        $imageFiles = File::where('attachment_type', $poiMorph)
            // attachment_id is a varchar: compare with string ids to use its index
            ->whereIn('attachment_id', $this->poisQuery()->selectRaw('CONCAT(id)'))
            ->get();

        $removed = 0;

        Db::transaction(function () use (&$removed, $user) {
            Db::table('quivi_poi_sources')->whereIn('poi_id', $this->poisQuery()->select('id'))->delete();
            $removed = $this->poisQuery()->delete();

            $this->status = self::STATUS_ROLLED_BACK;
            $this->rolled_back_at = Carbon::now();
            $this->rolled_back_by_id = $user ? $user->id : null;
            $this->rolled_back_count = $removed;
            $this->forceSave();
        });

        // After the commit: removes the attachment rows and the files on disk
        // (images downloaded later by poi:sync imageurls).
        foreach ($imageFiles as $file) {
            $file->delete();
        }

        Poi::flushFilterOptionsCache();

        return $removed;
    }

    /**
     * New batch with the same CSV file and options, used to re-import a batch
     * that was rolled back or failed. The caller runs the importer on it.
     */
    public function makeReimport($user = null)
    {
        if (!$this->canReimport()) {
            throw new ApplicationException('Si può reimportare solo un\'importazione annullata o fallita.');
        }

        $copy = new static;
        $copy->source = $this->source;
        $copy->delimiter = $this->delimiter;
        $copy->notes = $this->notes;
        $copy->reimport_of_id = $this->id;
        $copy->backend_user_id = $user ? $user->id : null;
        $copy->status = self::STATUS_RUNNING;
        $copy->save();
        $copy->storeFile($this->getFileLocalPath(), $this->file_name);

        return $copy;
    }
}
