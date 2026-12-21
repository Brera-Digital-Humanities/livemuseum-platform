<?php namespace Quivi\Poi\Controllers;

use Backend\Classes\Controller;
use BackendMenu;
use Flash;
use Quivi\Poi\Classes\PoiCsvExporter;
use Quivi\Poi\Classes\PoiCsvImporter;
use Quivi\Poi\Models\PoiImport;
use Redirect;
use Response;
use Validator;
use Winter\Storm\Exception\ValidationException;

/**
 * LiveMuseum > Import/Export: upload a CSV of new POIs, review the outcome, roll a batch
 * back, re-import it; export every POI to edit them in bulk and import them back.
 * See docs/import-poi-csv.md.
 */
class PoiImports extends Controller
{
    public $implement = [
        \Backend\Behaviors\ListController::class,
        \Backend\Behaviors\FormController::class,
    ];

    public $listConfig = 'config_list.yaml';
    public $formConfig = 'config_form.yaml';

    public $requiredPermissions = ['quivi.poi.imports'];

    /**
     * Rows of the log shown in the page; the full log is in the CSV report.
     */
    const LOG_PAGE_LIMIT = 500;

    public function __construct()
    {
        parent::__construct();
        BackendMenu::setContext('Quivi.Poi', 'poi', 'poiimports');

        // A batch is history: it can be created, rolled back or re-imported, not edited.
        $this->hiddenActions[] = 'update';
    }

    public function formBeforeCreate($model)
    {
        $validator = Validator::make(
            ['csv_file' => request()->file('csv_file')],
            ['csv_file' => 'required|file|max:' . PoiImport::MAX_FILE_KB],
            [
                'csv_file.required' => 'Seleziona il file CSV da importare.',
                'csv_file.max' => sprintf('Il file supera i %d MB: comprimilo in ZIP oppure dividilo.', PoiImport::MAX_FILE_KB / 1024),
                'csv_file.file' => 'Caricamento del file non riuscito: riprova.',
            ]
        );

        // By extension, not MIME type: CSVs are often detected as text/plain or
        // application/octet-stream.
        $validator->after(function ($validator) {
            $file = request()->file('csv_file');
            if ($file && !in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt', 'zip'], true)) {
                $validator->errors()->add('csv_file', 'Il file deve essere un CSV (.csv o .txt), anche compresso in ZIP.');
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $model->backend_user_id = $this->user->id;
        $model->status = PoiImport::STATUS_RUNNING;
    }

    /**
     * The batch is committed: keep the file, then run the import (it never
     * throws, a failure is recorded on the batch and shown in the summary page).
     */
    public function formAfterCreate($model)
    {
        $model->storeUploadedFile(request()->file('csv_file'));

        (new PoiCsvImporter)->run($model);
    }

    /**
     * The original CSV of a batch.
     */
    public function download($recordId = null)
    {
        $import = $this->formFindModelObject($recordId);

        if (!$import->hasStoredFile()) {
            return Response::make('File non disponibile.', 404);
        }

        $isZip = strtolower(pathinfo($import->getFileLocalPath(), PATHINFO_EXTENSION)) === 'zip';

        return Response::download($import->getFileLocalPath(), $import->file_name, [
            'Content-Type' => $isZip ? 'application/zip' : 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Every POI, in a ZIP with the CSV that can be edited and imported back.
     */
    public function export()
    {
        @set_time_limit(0);

        $name = 'livemuseum-poi-' . date('Y-m-d-Hi');
        $path = (new PoiCsvExporter)->createZip($name . '.csv');

        return Response::download($path, $name . '.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    /**
     * The POIs overwritten by a batch, as they were before it.
     */
    public function previous($recordId = null)
    {
        $import = $this->formFindModelObject($recordId);

        if (!$import->hasPreviousValues()) {
            return Response::make('File non disponibile.', 404);
        }

        return Response::download(
            $import->previousValuesPath(),
            sprintf('importazione-%d-valori-precedenti.csv', $import->id),
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function preview_onRollback($recordId = null)
    {
        $import = $this->formFindModelObject($recordId);
        $removed = $import->rollback($this->user);

        Flash::success(sprintf('Rollback eseguito: %d POI rimossi.', $removed));

        return Redirect::refresh();
    }

    public function preview_onReimport($recordId = null)
    {
        $import = $this->formFindModelObject($recordId);
        $copy = $import->makeReimport($this->user);
        (new PoiCsvImporter)->run($copy);

        Flash::success(sprintf('Reimportazione eseguita come importazione #%d: controlla il riepilogo.', $copy->id));

        return Redirect::to($this->actionUrl('preview', $copy->id));
    }

    /**
     * Example CSV with every accepted column (same as docs/esempio-import-poi.csv).
     */
    public function template()
    {
        return Response::make(PoiCsvImporter::templateCsv(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="esempio-import-poi.csv"',
        ]);
    }

    /**
     * Errors, duplicates and warnings of a batch as CSV, to fix the source file.
     */
    public function report($recordId = null)
    {
        $import = $this->formFindModelObject($recordId);
        $types = static::logTypeLabels();

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['riga', 'esito', 'titolo', 'dettaglio'], ';', '"', '');
        foreach ((array) $import->log as $entry) {
            fputcsv($handle, [
                $entry['row'],
                $types[$entry['type']] ?? $entry['type'],
                $entry['title'],
                $entry['message'],
            ], ';', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return Response::make($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="importazione-%d-segnalazioni.csv"', $import->id),
        ]);
    }

    protected static function logTypeLabels()
    {
        return [
            'error' => 'Errore (riga saltata)',
            'duplicate' => 'Duplicato (riga saltata)',
            'warning' => 'Avviso (riga importata)',
        ];
    }
}
