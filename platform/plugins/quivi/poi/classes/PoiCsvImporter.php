<?php namespace Quivi\Poi\Classes;

use Carbon\Carbon;
use Db;
use Illuminate\Support\Str;
use Quivi\Poi\Models\Poi;
use Quivi\Poi\Models\PoiImport;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Imports a CSV file (or a ZIP with one CSV) of POIs into a PoiImport batch.
 *
 * Rows without id are new POIs:
 * - rows matching an existing POI (same id_opendata, or same dedupe key = title +
 *   coordinates / city) are skipped as duplicates, never updated;
 * - every inserted POI gets import_id = batch id (see PoiImport::rollback()).
 *
 * Rows with an id overwrite that POI, only in PoiImport::MODE_UPDATE:
 * - the file is normally the one written by PoiCsvExporter. Columns not in the file are
 *   left alone, an empty cell clears the field;
 * - only the cells that differ from the POI are validated and saved, so old values that
 *   break today's rules don't block the other changes of their row;
 * - a POI modified after the export (column updated_at) is not overwritten.
 *
 * Invalid rows are skipped and logged; everything is saved in a single transaction, so
 * a crash leaves no partial batch.
 *
 * The accepted columns are CONTROL_FIELDS and FIELDS; docs/import-poi-csv.md documents
 * them and docs/esempio-import-poi.csv is templateCsv().
 */
class PoiCsvImporter
{
    /**
     * Max entries kept in the batch log (errors, duplicates, warnings).
     */
    const LOG_LIMIT = 5000;

    const INSERT_CHUNK = 500;

    const UPDATE_CHUNK = 500;

    /**
     * A spreadsheet cell holds 32,767 characters: longer texts come back cut.
     */
    const SPREADSHEET_CELL_LIMIT = 32000;

    /**
     * Max bytes of TEXT columns (descr, image_url, tickets_info, booking_info).
     */
    const TEXT_MAX_BYTES = 65535;

    /**
     * Columns that say which POI a row overwrites, and which version of it was exported.
     */
    const CONTROL_FIELDS = [
        'id' => ['label' => 'ID del POI da sovrascrivere (solo nella revisione massiva). Vuoto = nuovo POI', 'aliases' => ['id_poi']],
        'updated_at' => ['label' => 'Ultima modifica del POI, scritta dall\'esportazione: serve a non sovrascrivere modifiche più recenti', 'aliases' => []],
    ];

    /**
     * Accepted columns: POI column => definition.
     * Headers are matched case-insensitively, ignoring accents, spaces and dashes;
     * each column also accepts the listed Italian aliases.
     */
    const FIELDS = [
        'title' => ['label' => 'Titolo', 'aliases' => ['titolo', 'nome', 'denominazione'], 'max' => 255, 'required' => true],
        'category_app' => ['label' => 'Categoria', 'aliases' => ['categoria', 'categoria_app'], 'max' => 255],
        'type' => ['label' => 'Tipo', 'aliases' => ['tipo', 'tipologia'], 'max' => 255],
        'scheda_type' => ['label' => 'Tipo scheda', 'aliases' => ['tipo_scheda', 'scheda'], 'max' => 45],
        'address' => ['label' => 'Via e numero civico', 'aliases' => ['indirizzo', 'via'], 'max' => 255],
        'city' => ['label' => 'Città', 'aliases' => ['citta', 'comune'], 'max' => 255],
        'province' => ['label' => 'Provincia', 'aliases' => ['provincia'], 'max' => 255],
        'region' => ['label' => 'Regione', 'aliases' => ['regione'], 'max' => 255],
        'zipcode' => ['label' => 'CAP', 'aliases' => ['cap'], 'max' => 45],
        'fulladdress' => ['label' => 'Indirizzo completo. Vuoto = composto da via, città, provincia e regione', 'aliases' => ['indirizzo_completo'], 'max' => 255],
        'lat' => ['label' => 'Latitudine', 'aliases' => ['latitudine', 'latitude']],
        'lng' => ['label' => 'Longitudine', 'aliases' => ['longitudine', 'longitude', 'lon']],
        'descr' => ['label' => 'Descrizione', 'aliases' => ['descrizione', 'description'], 'text' => true],
        'phone' => ['label' => 'Telefono', 'aliases' => ['telefono'], 'max' => 255],
        'email' => ['label' => 'Email', 'aliases' => ['e_mail', 'mail'], 'max' => 255],
        'website' => ['label' => 'Sito web', 'aliases' => ['sito_web', 'sito'], 'max' => 512, 'url' => true],
        'image_url' => ['label' => 'URL immagine', 'aliases' => ['immagine', 'url_immagine'], 'text' => true, 'url' => true],
        'source_url' => ['label' => 'URL della fonte', 'aliases' => ['url_fonte', 'url_sorgente'], 'max' => 512, 'url' => true],
        'license' => ['label' => 'Licenza', 'aliases' => ['licenza'], 'max' => 255],
        'tickets_info' => ['label' => 'Info biglietti', 'aliases' => ['biglietti', 'info_biglietti'], 'text' => true],
        'booking_info' => ['label' => 'Info prenotazione', 'aliases' => ['prenotazione', 'info_prenotazione'], 'text' => true],
        'opening_days_info' => ['label' => 'Giorni di apertura', 'aliases' => ['giorni_apertura', 'giorni_di_apertura'], 'text' => true],
        'opening_hours_info' => ['label' => 'Orari di apertura', 'aliases' => ['orari_apertura', 'orari_di_apertura'], 'text' => true],
        'guided_tour_info' => ['label' => 'Visita guidata', 'aliases' => ['visita_guidata'], 'text' => true],
        'social_links' => ['label' => 'Profili social, uno per riga: "instagram https://..."', 'aliases' => ['social'], 'links' => 'network'],
        'related_links' => ['label' => 'Siti correlati, uno per riga: "Titolo https://..."', 'aliases' => ['siti_correlati'], 'links' => 'label'],
        'external_links' => ['label' => 'Collegamenti esterni, uno per riga: "Titolo https://..."', 'aliases' => ['collegamenti_esterni'], 'links' => 'label'],
        'id_opendata' => ['label' => 'Identificativo esterno', 'aliases' => ['identificativo', 'uri'], 'max' => 255],
        'code' => ['label' => 'Codice', 'aliases' => ['codice'], 'max' => 255],
    ];

    /**
     * Networks of social_links: the options in models/poi/fields.yaml.
     */
    const SOCIAL_NETWORKS = ['instagram', 'facebook', 'x', 'youtube', 'tiktok', 'linkedin', 'threads', 'other'];

    /**
     * Rows of the downloadable template (docs/esempio-import-poi.csv).
     */
    const EXAMPLE_ROWS = [
        [
            'title' => '[ESEMPIO] Museo civico di storia locale',
            'category_app' => 'Museo',
            'type' => 'Museo, Galleria e/o raccolta',
            'scheda_type' => 'base',
            'address' => 'Via Roma 1',
            'city' => 'Bergamo',
            'province' => 'Bergamo',
            'region' => 'Lombardia',
            'zipcode' => '24121',
            'lat' => '45,6983',
            'lng' => '9,6773',
            'descr' => 'Raccolta di reperti e documenti sulla storia della città; aperto tutto l\'anno.',
            'phone' => '+39 035 000000',
            'email' => 'info@example.org',
            'website' => 'https://www.example.org',
            'source_url' => 'https://www.example.org/musei/1',
            'license' => 'CC BY 4.0',
            'tickets_info' => 'Intero 5 €, ridotto 3 €',
            'booking_info' => 'Prenotazione consigliata per i gruppi',
            'opening_days_info' => 'Da martedì a domenica',
            'opening_hours_info' => '9:00 - 18:00',
            'social_links' => "instagram https://www.instagram.com/example\nfacebook https://www.facebook.com/example",
            'external_links' => 'Wikipedia https://it.wikipedia.org/wiki/Bergamo',
            'id_opendata' => 'https://www.example.org/musei/1',
        ],
        [
            'title' => '[ESEMPIO] Chiesa di San Michele',
            'category_app' => 'Chiesa',
            'type' => 'Chiesa',
            'address' => 'Piazza San Michele',
            'city' => 'Lucca',
            'province' => 'Lucca',
            'region' => 'Toscana',
            'zipcode' => '55100',
            'lat' => '43.8430',
            'lng' => '10.5050',
            'descr' => "Chiesa romanica con facciata in marmo.\nIl testo può andare a capo se è tra virgolette.",
            'image_url' => 'https://www.example.org/immagini/san-michele.jpg',
            'license' => 'CC BY-SA 4.0',
        ],
        [
            'title' => '[ESEMPIO] Torre civica',
            'category_app' => 'Architettura Fortificata',
            'city' => 'Pavia',
            'province' => 'Pavia',
            'region' => 'Lombardia',
            'descr' => 'Senza coordinate: in questo caso la città è obbligatoria.',
        ],
    ];

    /**
     * @var PoiImport
     */
    protected $import;

    protected $log = [];

    protected $counts = [];

    /**
     * Known region/province spellings (lowercase => stored value), to reuse the
     * existing spelling and warn about values no POI uses yet (typos split the
     * backend filters).
     */
    protected $knownValues = [];

    protected $seenOpendata = [];

    protected $seenDedupe = [];

    protected $pending = [];

    /**
     * Rows with an id waiting to be compared with their POI.
     */
    protected $pendingUpdates = [];

    /**
     * POI id => row of the file that overwrites it
     */
    protected $seenIds = [];

    /**
     * Open handle of PoiImport::previousValuesPath(), once a POI has changed.
     */
    protected $previousValues;

    protected $now;

    /**
     * Runs the import of the batch's stored CSV and stores the outcome on $import.
     * Never throws: a failure marks the batch as failed with the reason.
     */
    public function run(PoiImport $import)
    {
        @set_time_limit(0);
        ignore_user_abort(true);
        Db::connection()->disableQueryLog();

        $this->import = $import;
        $this->log = [];
        $this->counts = ['rows' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'duplicate' => 0, 'error' => 0, 'warning' => 0];
        $this->seenOpendata = [];
        $this->seenDedupe = [];
        $this->seenIds = [];
        $this->pending = [];
        $this->pendingUpdates = [];
        $this->previousValues = null;
        $this->now = Carbon::now();
        $locked = false;

        $import->status = PoiImport::STATUS_RUNNING;
        $import->started_at = $this->now;
        $import->finished_at = null;
        $import->message = null;
        $import->forceSave();

        try {
            if (!$locked = PoiImport::acquireLock()) {
                throw new RuntimeException('Un\'altra importazione è in corso: attendi che finisca e riprova.');
            }

            $this->loadKnownValues();

            $this->withCsvFile($import->getFileLocalPath(), function ($path) {
                Db::transaction(function () use ($path) {
                    $this->processFile($path);
                });
            });

            $import->status = PoiImport::STATUS_COMPLETED;
        }
        catch (Throwable $e) {
            $import->status = PoiImport::STATUS_FAILED;
            $import->message = $e instanceof RuntimeException ? $e->getMessage() : 'Errore imprevisto: ' . $e->getMessage();
            // The transaction was rolled back: nothing was created or changed.
            $this->counts['created'] = $this->counts['updated'] = $this->counts['unchanged'] = 0;
            $this->closePreviousValues(true);
            if (!$e instanceof RuntimeException) {
                traceLog($e);
            }
        }
        finally {
            $this->closePreviousValues();
            if ($locked) {
                PoiImport::releaseLock();
            }
        }

        // Rows with an id are processed in blocks, after the new ones around them
        usort($this->log, function ($a, $b) {
            return $a['row'] <=> $b['row'];
        });

        $import->rows_total = $this->counts['rows'];
        $import->created_count = $this->counts['created'];
        $import->updated_count = $this->counts['updated'];
        $import->unchanged_count = $this->counts['unchanged'];
        $import->duplicate_count = $this->counts['duplicate'];
        $import->error_count = $this->counts['error'];
        $import->warning_count = $this->counts['warning'];
        $import->log = $this->log;
        $import->finished_at = Carbon::now();
        $import->forceSave();

        if ($this->counts['created'] || $this->counts['updated']) {
            Poi::flushFilterOptionsCache();
        }

        return $import;
    }

    //
    // File reading
    //

    /**
     * Calls $callback with the path of the CSV, extracted to a temporary file when the
     * batch has a ZIP.
     */
    protected function withCsvFile($path, callable $callback)
    {
        if (!$path || !is_readable($path)) {
            throw new RuntimeException('File CSV non trovato.');
        }

        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'zip') {
            return $callback($path);
        }

        $csvPath = tempnam(sys_get_temp_dir(), 'poi-csv');

        try {
            $this->extractCsv($path, $csvPath);

            return $callback($csvPath);
        }
        finally {
            @unlink($csvPath);
        }
    }

    protected function extractCsv($zipPath, $csvPath)
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Il file ZIP non si può aprire: ricrealo e riprova.');
        }

        try {
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                // macOS adds a hidden "__MACOSX/._name.csv" for each file
                if (preg_match('~\.(csv|txt)$~i', $stat['name']) && $stat['name'][0] !== '_' && basename($stat['name'])[0] !== '.') {
                    $entries[$i] = $stat['size'];
                }
            }

            if (count($entries) !== 1) {
                throw new RuntimeException(sprintf('Il file ZIP deve contenere un solo file CSV: ne contiene %d.', count($entries)));
            }

            $limit = PoiImport::MAX_UNZIPPED_KB * 1024;
            $source = $zip->getStream($zip->getNameIndex(key($entries)));
            $target = fopen($csvPath, 'w');
            // The size written in the ZIP may be false: stop reading at the limit
            $copied = $source && $target ? stream_copy_to_stream($source, $target, $limit + 1) : false;

            if ($copied > $limit) {
                throw new RuntimeException(sprintf('Il CSV nel file ZIP supera i %d MB.', PoiImport::MAX_UNZIPPED_KB / 1024));
            }

            if ($copied !== current($entries) || !fclose($target)) {
                throw new RuntimeException('Il CSV non si può estrarre dal file ZIP: il file è danneggiato o manca spazio sul server.');
            }
        }
        finally {
            $zip->close();
        }
    }

    protected function processFile($path)
    {
        $encoding = $this->detectEncoding($path);
        $this->import->encoding = $encoding;

        if ($this->import->isUpdateMode() && $encoding !== 'UTF-8') {
            // Characters like "č" are already lost in the file, also in the cells nobody edited
            throw new RuntimeException(
                'Il file non è in UTF-8: in questa codifica alcuni caratteri dei testi esistenti vanno persi. '
                . 'In Excel salvalo come "CSV UTF-8 (delimitato da virgole)" e riprova.'
            );
        }

        $handle = fopen($path, 'r');

        try {
            $headerLine = $this->firstLine($handle);
            if ($headerLine === null) {
                throw new RuntimeException('Il file è vuoto.');
            }

            $delimiter = $this->import->getDelimiterCharacter() ?: $this->detectDelimiter($headerLine);
            rewind($handle);
            $this->skipBom($handle);

            $headers = $this->readCsvRow($handle, $delimiter, $encoding);
            $columns = $this->mapHeaders($headers);

            $rowNumber = 1;
            while (($values = $this->readCsvRow($handle, $delimiter, $encoding)) !== null) {
                $rowNumber++;
                $this->processRow($rowNumber, $headers, $columns, $values);
            }

            $this->flushPending();
            $this->flushUpdates();
        }
        finally {
            fclose($handle);
        }
    }

    /**
     * UTF-8 (with or without BOM) or, when any line is not valid UTF-8, Windows-1252
     * (the default of Excel "CSV (delimitato dal separatore di elenco)").
     */
    protected function detectEncoding($path)
    {
        $handle = fopen($path, 'r');
        $encoding = 'UTF-8';

        while (($line = fgets($handle)) !== false) {
            if (!mb_check_encoding($line, 'UTF-8')) {
                $encoding = 'Windows-1252';
                break;
            }
        }

        fclose($handle);

        return $encoding;
    }

    protected function firstLine($handle)
    {
        $this->skipBom($handle);
        $line = fgets($handle);

        return $line === false || trim($line) === '' ? null : $line;
    }

    protected function skipBom($handle)
    {
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
    }

    /**
     * The candidate appearing most often in the header line.
     */
    protected function detectDelimiter($headerLine)
    {
        $best = ',';
        $bestCount = 0;

        foreach ([';', ',', "\t"] as $candidate) {
            $count = substr_count($headerLine, $candidate);
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * Next record (quoted fields may span several lines), or null at the end.
     */
    protected function readCsvRow($handle, $delimiter, $encoding)
    {
        // Empty escape: RFC 4180, a quote inside a quoted field is written "".
        $values = fgetcsv($handle, 0, $delimiter, '"', '');

        if ($values === false) {
            return null;
        }

        return array_map(function ($value) use ($encoding) {
            $value = (string) $value;

            return $encoding === 'UTF-8' ? $value : mb_convert_encoding($value, 'UTF-8', $encoding);
        }, $values);
    }

    /**
     * @return array column index => POI column
     */
    protected function mapHeaders(array $headers)
    {
        $lookup = [];
        foreach (self::CONTROL_FIELDS + self::FIELDS as $field => $definition) {
            foreach (array_merge([$field], $definition['aliases']) as $name) {
                $lookup[static::normalizeHeader($name)] = $field;
            }
        }

        $columns = [];
        $ignored = [];

        foreach ($headers as $index => $header) {
            $normalized = static::normalizeHeader($header);
            if ($normalized === '') {
                continue;
            }

            $field = $lookup[$normalized] ?? null;
            if (!$field) {
                $ignored[] = trim($header);
                continue;
            }

            if (in_array($field, $columns, true)) {
                throw new RuntimeException(sprintf(
                    'La colonna "%s" compare due volte (anche come "%s"): tienine una sola.',
                    $field,
                    trim($header)
                ));
            }

            $columns[$index] = $field;
        }

        $updateMode = $this->import->isUpdateMode();

        // A revision may change a few columns only
        $required = $updateMode ? 'id' : 'title';

        if (!in_array($required, $columns, true)) {
            $read = array_map(function ($header) {
                return '"' . mb_strimwidth(trim($header), 0, 60, '...') . '"';
            }, array_slice($headers, 0, 10));

            throw new RuntimeException(
                ($updateMode
                    ? 'Manca la colonna "id", necessaria per la revisione massiva. '
                    : 'Manca la colonna obbligatoria "title" (o "titolo"/"nome"). ')
                . 'Controlla che la prima riga contenga le intestazioni e che il separatore sia corretto. Intestazioni lette: ' . implode(', ', $read) . '.'
            );
        }

        $this->import->ignored_columns = $ignored ?: null;

        return $columns;
    }

    public static function normalizeHeader($header)
    {
        $header = Str::ascii(mb_strtolower(trim((string) $header)));
        $header = preg_replace('/[^a-z0-9]+/', '_', $header);

        return trim($header, '_');
    }

    //
    // Rows
    //

    protected function processRow($rowNumber, array $headers, array $columns, array $values)
    {
        if (!array_filter($values, function ($value) {
            return trim($value) !== '';
        })) {
            return; // blank line, e.g. trailing rows saved by Excel
        }

        $this->counts['rows']++;

        $data = [];
        foreach ($columns as $index => $field) {
            $data[$field] = PoiCsvExporter::unprotect(PoiCsvExporter::cleanText($values[$index] ?? ''));
        }

        $title = $data['title'] ?? null;
        $id = $data['id'] ?? null;
        $exportedAt = $data['updated_at'] ?? null;
        unset($data['id'], $data['updated_at']);

        if ($id !== null && !$this->import->isUpdateMode()) {
            throw new RuntimeException(sprintf(
                'La colonna "id" è valorizzata (riga %d, id %s). Per sovrascrivere i POI con quell\'id scegli "Revisione massiva"; '
                . 'se invece è l\'identificativo della fonte, rinomina la colonna in "id_opendata" o toglila.',
                $rowNumber,
                mb_strimwidth($id, 0, 40, '...')
            ));
        }

        // Extra empty cells (e.g. "a;b;c;;" saved by Excel) are harmless.
        $extra = array_slice($values, count($headers));
        if (array_filter($extra, function ($value) {
            return trim($value) !== '';
        })) {
            $this->addLog('error', $rowNumber, $title, sprintf(
                'la riga ha %d colonne, l\'intestazione %d: controlla separatore e virgolette',
                count($values),
                count($headers)
            ));
            return;
        }

        if ($id !== null) {
            // A missing cell is not an empty one: it must not clear the field
            if (count($values) < count($headers)) {
                $this->addLog('error', $rowNumber, $title, sprintf(
                    'la riga ha solo %d colonne su %d: controlla separatore e virgolette',
                    count($values),
                    count($headers)
                ));
                return;
            }

            $this->queueUpdate($id, $data, $exportedAt, $rowNumber);
            return;
        }

        if ($errors = $this->validate($data)) {
            $this->addLog('error', $rowNumber, $title, implode('; ', $errors));
            return;
        }

        $warnings = $this->normalize($data);

        if ($duplicate = $this->findDuplicate($data, $rowNumber)) {
            $this->addLog('duplicate', $rowNumber, $title, $duplicate);
            return;
        }

        foreach ($warnings as $warning) {
            $this->addLog('warning', $rowNumber, $title, $warning);
        }

        $raw = [];
        foreach ($headers as $index => $header) {
            $raw[trim($header)] = $values[$index] ?? null;
        }

        $this->queueInsert($data, $raw, $rowNumber);
    }

    /**
     * @return array Error messages (the row is skipped)
     */
    protected function validate(array &$data)
    {
        $errors = [];

        foreach (self::FIELDS as $field => $definition) {
            $value = $data[$field] ?? null;

            if (!empty($definition['required']) && $value === null) {
                $errors[] = sprintf('"%s" è obbligatorio', $field);
                continue;
            }

            if ($value === null) {
                continue;
            }

            if ($error = $this->validateField($field, $value)) {
                $errors[] = $error;
            }
            else {
                $data[$field] = $value;
            }
        }

        if ($error = $this->validatePosition($data['lat'] ?? null, $data['lng'] ?? null, $data['city'] ?? null)) {
            $errors[] = $error;
        }

        return $errors;
    }

    /**
     * Checks a value that is not empty and turns it into the one to store.
     *
     * @return string|null Error message
     */
    protected function validateField($field, &$value)
    {
        $definition = self::FIELDS[$field];

        if (!mb_check_encoding($value, 'UTF-8')) {
            return sprintf('"%s" contiene caratteri non validi', $field);
        }

        if (!empty($definition['links'])) {
            return $this->parseLinks($field, $definition['links'], $value);
        }

        if (!empty($definition['url'])) {
            $url = $this->normalizeUrl($value);
            if ($url === null) {
                return sprintf('"%s" non è un indirizzo web valido (%s)', $field, $value);
            }
            $value = $url;
        }

        if (isset($definition['max']) && mb_strlen($value) > $definition['max']) {
            return sprintf('"%s" supera i %d caratteri', $field, $definition['max']);
        }

        if (!empty($definition['text']) && strlen($value) > self::TEXT_MAX_BYTES) {
            return sprintf('"%s" è troppo lungo (max circa 64.000 caratteri)', $field);
        }

        switch ($field) {
            case 'email':
                return filter_var($value, FILTER_VALIDATE_EMAIL) ? null : sprintf('email non valida (%s)', $value);

            case 'category_app':
                $category = PoiCategories::canonicalName($value);
                if ($category === null) {
                    return sprintf('categoria "%s" non riconosciuta (vedi l\'elenco delle categorie)', $value);
                }
                $value = $category;
                return null;

            case 'scheda_type':
                $schedaType = strtolower($value);
                if ($schedaType === Poi::SCHEDA_ENHANCED) {
                    return sprintf('tipo scheda "%s" non importabile: si imposta da solo quando si pubblica la scheda editoriale', $value);
                }
                if (!array_key_exists($schedaType, Poi::assignableSchedaTypes())) {
                    return sprintf('tipo scheda "%s" non valido (%s)', $value, implode(', ', array_keys(Poi::assignableSchedaTypes())));
                }
                $value = $schedaType;
                return null;

            case 'lat':
                $lat = $this->coordinate($value, 90);
                if ($lat === null) {
                    return sprintf('latitudine non valida (%s): usa un numero tra -90 e 90, es. 45,4642', $value);
                }
                $value = $lat;
                return null;

            case 'lng':
                $lng = $this->coordinate($value, 180);
                if ($lng === null) {
                    return sprintf('longitudine non valida (%s): usa un numero tra -180 e 180, es. 9,1900', $value);
                }
                $value = $lng;
                return null;
        }

        return null;
    }

    /**
     * @return string|null Error message
     */
    protected function validatePosition($lat, $lng, $city)
    {
        if (($lat === null) !== ($lng === null)) {
            return 'servono sia la latitudine sia la longitudine';
        }

        if ($lat === null && $city === null) {
            return 'servono le coordinate (lat/lng) oppure almeno la città, per riconoscere i duplicati';
        }

        return null;
    }

    /**
     * Turns the lines "Titolo https://..." into the JSON stored in the POI.
     *
     * @return string|null Error message
     */
    protected function parseLinks($field, $key, &$value)
    {
        $links = [];

        foreach (preg_split('/\n+/', $value) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (!preg_match('~^(?:(.*)\s)?(\S+\.\S+)$~u', $line, $match) || !($url = $this->normalizeUrl($match[2]))) {
                return sprintf('"%s": la riga "%s" non finisce con un indirizzo web valido', $field, $line);
            }

            $label = trim($match[1]);

            if ($key === 'network') {
                $label = mb_strtolower(rtrim($label, ': '));
                if (!in_array($label, self::SOCIAL_NETWORKS, true)) {
                    return sprintf('"%s": la riga "%s" deve iniziare con uno tra %s', $field, $line, implode(', ', self::SOCIAL_NETWORKS));
                }
            }

            $links[] = [$key => $label, 'url' => $url];
        }

        $value = $links ? json_encode($links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        return null;
    }

    /**
     * Defaults and existing spellings. @return array Warning messages
     */
    protected function normalize(array &$data)
    {
        $warnings = [];

        $data['category_app'] = $data['category_app'] ?? PoiCategories::DEFAULT_NAME;
        $data['type'] = $data['type'] ?? $data['category_app'];
        $data['scheda_type'] = $data['scheda_type'] ?? 'base';

        foreach (['region', 'province'] as $field) {
            if (isset($data[$field]) && $warning = $this->useKnownSpelling($field, $data[$field])) {
                $warnings[] = $warning;
            }
        }

        if (!isset($data['fulladdress'])) {
            $data['fulladdress'] = Poi::composeFullAddress($data);
        }

        return $warnings;
    }

    /**
     * Rewrites a region or province as the other POIs do. @return string|null Warning
     */
    protected function useKnownSpelling($field, &$value)
    {
        $known = $this->knownValues[$field][mb_strtolower($value)] ?? null;
        if ($known !== null) {
            $value = $known;
            return null;
        }

        return sprintf(
            '%s "%s" non usata da nessun altro POI: controlla che sia scritta come le altre (es. nome completo, non la sigla)',
            self::FIELDS[$field]['label'],
            $value
        );
    }

    /**
     * @return string|null Why the row is a duplicate, null if it is new
     */
    protected function findDuplicate(array &$data, $rowNumber)
    {
        $data['dedupe_key'] = Poi::makeDedupeKey($data['title'], $data['lat'] ?? null, $data['lng'] ?? null, $data['city'] ?? null);

        if ($opendata = $data['id_opendata'] ?? null) {
            if (isset($this->seenOpendata[$opendata])) {
                return sprintf('stesso identificativo esterno della riga %d', $this->seenOpendata[$opendata]);
            }

            // Includes soft-deleted POIs: id_opendata is a unique index.
            $existing = Db::table('quivi_poi_pois')->where('id_opendata', $opendata)->first(['id', 'deleted_at']);
            if ($existing) {
                return sprintf(
                    'identificativo esterno già usato dal POI #%d%s',
                    $existing->id,
                    $existing->deleted_at ? ' (eliminato)' : ''
                );
            }
        }

        if (isset($this->seenDedupe[$data['dedupe_key']])) {
            return sprintf('stesso titolo e stessa posizione della riga %d', $this->seenDedupe[$data['dedupe_key']]);
        }

        $existingId = Db::table('quivi_poi_pois')
            ->where('dedupe_key', $data['dedupe_key'])
            ->whereNull('deleted_at')
            ->value('id');

        if ($existingId) {
            return sprintf('già presente come POI #%d (stesso titolo e stessa posizione)', $existingId);
        }

        if ($opendata) {
            $this->seenOpendata[$opendata] = $rowNumber;
        }
        $this->seenDedupe[$data['dedupe_key']] = $rowNumber;

        return null;
    }

    //
    // Insert
    //

    protected function queueInsert(array $data, array $raw, $rowNumber)
    {
        $title = $data['title'];
        $slug = Str::slug($title);
        $lat = $data['lat'] ?? null;
        $lng = $data['lng'] ?? null;

        $row = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $row[$field] = $data[$field] ?? null;
        }

        $row['slug'] = $slug ? substr($slug, 0, 255) : null;
        $row['code'] = $row['code'] ?? ($slug ? substr($slug, 0, 255) : null);
        $row['scheda_type'] = $data['scheda_type'];
        $row['source'] = mb_substr($this->import->source, 0, 255);
        $row['source_file'] = mb_substr('csv-import/' . $this->import->id . '/' . $this->import->file_name, 0, 512);
        $row['dedupe_key'] = $data['dedupe_key'];
        $row['raw_data'] = json_encode(['csv_row' => $rowNumber] + $raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $row['location'] = $this->locationValue($lat, $lng);
        $row['import_id'] = $this->import->id;
        $row['imported_at'] = $this->now;
        $row['created_at'] = $this->now;
        $row['updated_at'] = $this->now;

        $this->pending[] = $row;
        $this->counts['created']++;

        if (count($this->pending) >= self::INSERT_CHUNK) {
            $this->flushPending();
        }
    }

    protected function flushPending()
    {
        if ($this->pending) {
            Db::table('quivi_poi_pois')->insert($this->pending);
            $this->pending = [];
        }
    }

    protected function locationValue($lat, $lng)
    {
        return $lat !== null && $lng !== null
            ? Db::raw(sprintf('ST_SRID(POINT(%.7F, %.7F), 4326)', $lng, $lat))
            : null;
    }

    //
    // Update
    //

    protected function queueUpdate($id, array $data, $exportedAt, $rowNumber)
    {
        $title = $data['title'] ?? null;

        if (!preg_match('/^[1-9]\d{0,9}$/D', $id)) {
            $this->addLog('error', $rowNumber, $title, sprintf('id non valido (%s)', mb_strimwidth($id, 0, 40, '...')));
            return;
        }

        if (isset($this->seenIds[$id])) {
            $this->addLog('error', $rowNumber, $title, sprintf('l\'id %s è già nella riga %d', $id, $this->seenIds[$id]));
            return;
        }
        $this->seenIds[$id] = $rowNumber;

        $this->pendingUpdates[$id] = [$data, $exportedAt, $rowNumber];

        if (count($this->pendingUpdates) >= self::UPDATE_CHUNK) {
            $this->flushUpdates();
        }
    }

    protected function flushUpdates()
    {
        if (!$this->pendingUpdates) {
            return;
        }

        $updates = $this->pendingUpdates;
        $this->pendingUpdates = [];

        $pois = Db::table('quivi_poi_pois')
            ->whereIn('id', array_keys($updates))
            ->whereNull('deleted_at')
            ->get(PoiCsvExporter::columns())
            ->keyBy('id');

        foreach ($updates as $id => [$data, $exportedAt, $rowNumber]) {
            $title = $data['title'] ?? null;

            if (!$poi = $pois->get($id)) {
                $this->addLog('error', $rowNumber, $title, sprintf('il POI #%d non esiste o è stato eliminato', $id));
                continue;
            }

            $this->updatePoi($poi, $data, $exportedAt, $rowNumber);
        }
    }

    /**
     * Saves the cells that differ from the POI.
     */
    protected function updatePoi($poi, array $data, $exportedAt, $rowNumber)
    {
        $title = $data['title'] ?? $poi->title;
        $errors = [];
        $warnings = [];

        $edited = [];
        foreach ($data as $field => $value) {
            if ($value !== PoiCsvExporter::poiValue($field, $poi)) {
                $edited[$field] = $value;
            }
        }

        if (array_key_exists('scheda_type', $edited) && $warning = $this->keepEnhancedScheda($poi, $edited)) {
            $warnings[] = $warning;
        }

        $changes = [];
        foreach ($edited as $field => $value) {
            if ($value === null) {
                $error = $this->clearField($field, $value);
            } elseif ($this->isCutBySpreadsheet($field, $value, $poi)) {
                $error = sprintf('"%s" è stata troncata dal foglio di calcolo (massimo 32.767 caratteri per cella): togli questa riga dal file e modifica il POI dal backend', $field);
            } else {
                $error = $this->validateField($field, $value);
                if (!$error && in_array($field, ['region', 'province'], true) && $warning = $this->useKnownSpelling($field, $value)) {
                    $warnings[] = $warning;
                }
            }

            if ($error) {
                $errors[] = $error;
            } elseif (!$this->isSameValue($field, $value, $poi->$field)) {
                $changes[$field] = $value;
            }
        }

        // After the values are in their stored form: a file imported twice has no changes left
        if (($errors || $changes) && $error = $this->findNewerVersion($poi, $exportedAt)) {
            $this->addLog('error', $rowNumber, $title, $error);
            return;
        }

        if (!$errors && array_intersect(['lat', 'lng', 'city'], array_keys($changes))) {
            $final = $changes + (array) $poi;
            if ($error = $this->validatePosition($final['lat'], $final['lng'], $final['city'])) {
                $errors[] = $error;
            }
        }

        if (!$errors && isset($changes['id_opendata']) && $error = $this->findOpendataConflict($poi->id, $changes['id_opendata'], $rowNumber)) {
            $errors[] = $error;
        }

        if ($errors) {
            $this->addLog('error', $rowNumber, $title, implode('; ', $errors));
            return;
        }

        if ($changes) {
            $this->completeChanges($poi, $changes, $warnings);
        }

        if ($changes) {
            $updated = Db::table('quivi_poi_pois')
                ->where('id', $poi->id)
                // Saved by someone else while the import was running
                ->where('updated_at', $poi->updated_at)
                ->update($changes + ['updated_at' => $this->now]);

            if (!$updated) {
                $this->addLog('error', $rowNumber, $title, 'il POI è stato modificato durante l\'importazione: riesportalo e riprova');
                return;
            }

            $this->keepPreviousValues($poi);
            $this->counts['updated']++;
        } else {
            $this->counts['unchanged']++;
        }

        foreach ($warnings as $warning) {
            $this->addLog('warning', $rowNumber, $title, $warning);
        }
    }

    /**
     * The "Valorizzata" type follows the editorial sheet (see Story::syncSchedaType()):
     * a file can't set it nor remove it. @return string|null Warning
     */
    protected function keepEnhancedScheda($poi, array &$edited)
    {
        $value = strtolower((string) $edited['scheda_type']);

        if ($poi->scheda_type !== Poi::SCHEDA_ENHANCED && $value !== Poi::SCHEDA_ENHANCED) {
            return null;
        }

        unset($edited['scheda_type']);

        return $poi->scheda_type === Poi::SCHEDA_ENHANCED
            ? 'tipo scheda non modificato: il POI ha una scheda editoriale pubblicata'
            : sprintf('tipo scheda "%s" ignorato: si imposta da solo quando si pubblica la scheda editoriale', $value);
    }

    /**
     * @return string|null Error when the POI was saved after the file was exported
     */
    protected function findNewerVersion($poi, $exportedAt)
    {
        if ($exportedAt === null || $poi->updated_at === null) {
            return null;
        }

        // A spreadsheet may rewrite the date its own way, without the seconds
        foreach (['Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'd/m/Y H:i:s', 'Y-m-d\TH:i', 'Y-m-d H:i', 'd/m/Y H:i'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $exportedAt);
            if (!$date || $date->format($format) !== $exportedAt) {
                continue;
            }

            $saved = new \DateTime($poi->updated_at);
            if (substr($format, -1) !== 's') {
                $saved->setTime((int) $saved->format('H'), (int) $saved->format('i'));
            }

            return $saved > $date
                ? sprintf(
                    'il POI è stato modificato dopo l\'esportazione del file (ultima modifica: %s): riesportalo, oppure togli la colonna "updated_at" per sovrascriverlo comunque',
                    Carbon::parse($poi->updated_at)->format('d/m/Y')
                )
                : null;
        }

        return sprintf('data "updated_at" non riconosciuta (%s): lasciala com\'è nel file esportato, oppure togli la colonna', $exportedAt);
    }

    /**
     * Value of a field whose cell was emptied. @return string|null Error message
     */
    protected function clearField($field, &$value)
    {
        if (!empty(self::FIELDS[$field]['required'])) {
            return sprintf('"%s" è obbligatorio', $field);
        }

        if ($field === 'category_app') {
            $value = PoiCategories::DEFAULT_NAME;
        } elseif ($field === 'scheda_type') {
            $value = Poi::SCHEDA_BASE;
        }

        return null;
    }

    protected function isCutBySpreadsheet($field, $value, $poi)
    {
        return !empty(self::FIELDS[$field]['text'])
            && mb_strlen($value) >= self::SPREADSHEET_CELL_LIMIT
            && strpos((string) PoiCsvExporter::poiValue($field, $poi), $value) === 0;
    }

    /**
     * The same value written another way: "45.4642" for "45,4642", "www.example.org".
     */
    protected function isSameValue($field, $value, $current)
    {
        if ($value === null || $current === null) {
            return $value === $current;
        }

        if ($field === 'lat' || $field === 'lng') {
            return round((float) $current, 7) === $value;
        }

        if (!empty(self::FIELDS[$field]['links'])) {
            return json_decode($value, true) == json_decode($current, true);
        }

        return $value === $current;
    }

    protected function findOpendataConflict($poiId, $opendata, $rowNumber)
    {
        if (isset($this->seenOpendata[$opendata])) {
            return sprintf('stesso identificativo esterno della riga %d', $this->seenOpendata[$opendata]);
        }

        // Includes soft-deleted POIs: id_opendata is a unique index.
        $existing = Db::table('quivi_poi_pois')
            ->where('id_opendata', $opendata)
            ->where('id', '<>', $poiId)
            ->first(['id', 'deleted_at']);

        if ($existing) {
            return sprintf('identificativo esterno già usato dal POI #%d%s', $existing->id, $existing->deleted_at ? ' (eliminato)' : '');
        }

        $this->seenOpendata[$opendata] = $rowNumber;

        return null;
    }

    /**
     * Adds the values that depend on the changed ones: full address, map position, key
     * of the duplicates.
     */
    protected function completeChanges($poi, array &$changes, array &$warnings)
    {
        $final = $changes + (array) $poi;

        if (array_key_exists('fulladdress', $changes)) {
            $changes['fulladdress'] = $changes['fulladdress'] ?? Poi::composeFullAddress($final);
        } elseif (array_intersect(Poi::ADDRESS_PARTS, array_keys($changes))
            // Written by hand: the importer can't know what to change in it
            && ($poi->fulladdress === null || $poi->fulladdress === Poi::composeFullAddress((array) $poi))
        ) {
            $changes['fulladdress'] = Poi::composeFullAddress($final);
        }

        if (array_key_exists('fulladdress', $changes) && $changes['fulladdress'] === $poi->fulladdress) {
            unset($changes['fulladdress']);
        }

        if (array_key_exists('lat', $changes) || array_key_exists('lng', $changes)) {
            $changes['location'] = $this->locationValue($final['lat'], $final['lng']);
        }

        if (array_intersect(['title', 'lat', 'lng', 'city'], array_keys($changes))) {
            $key = Poi::makeDedupeKey($final['title'], $final['lat'], $final['lng'], $final['city']);
            $changes['dedupe_key'] = $key;

            $twin = $key === null ? null : Db::table('quivi_poi_pois')
                ->where('dedupe_key', $key)
                ->whereNull('deleted_at')
                ->where('id', '<>', $poi->id)
                ->value('id');

            if ($twin) {
                $warnings[] = sprintf('ora ha lo stesso titolo e la stessa posizione del POI #%d: controlla che non sia un doppione', $twin);
            }
        }
    }

    /**
     * Writes the POI as it was before the import, in the format of the export but without
     * updated_at: imported back, the file restores it.
     */
    protected function keepPreviousValues($poi)
    {
        $columns = array_values(array_diff(PoiCsvExporter::columns(), ['updated_at']));

        if (!$this->previousValues) {
            $path = $this->import->previousValuesPath();
            @mkdir(dirname($path), 0755, true);
            $this->previousValues = fopen($path, 'w');
            if (!$this->previousValues) {
                throw new RuntimeException('Impossibile salvare sul server i valori precedenti dei POI.');
            }
            PoiCsvExporter::writeHeader($this->previousValues, $columns);
        }

        PoiCsvExporter::writeRow($this->previousValues, $columns, $poi);
    }

    protected function closePreviousValues($delete = false)
    {
        if ($this->previousValues) {
            fclose($this->previousValues);
            $this->previousValues = null;

            if ($delete) {
                @unlink($this->import->previousValuesPath());
            }
        }
    }

    //
    // Values
    //

    protected function loadKnownValues()
    {
        $poi = new Poi;
        $this->knownValues = [
            'region' => $this->lowercaseIndex($poi->getRegionFilterOptions()),
            'province' => $this->lowercaseIndex($poi->getProvinceFilterOptions()),
        ];
    }

    protected function lowercaseIndex(array $options)
    {
        $index = [];
        foreach (array_keys($options) as $value) {
            if ($value !== Poi::FILTER_EMPTY) {
                $index[mb_strtolower($value)] = $value;
            }
        }

        return $index;
    }

    /**
     * Accepts both 45.4642 and 45,4642. Null if not a number in [-$max, $max] or 0.
     */
    protected function coordinate($value, $max)
    {
        $value = str_replace([',', ' '], ['.', ''], $value);

        if (!is_numeric($value)) {
            return null;
        }

        $value = (float) $value;
        if ($value < -$max || $value > $max || $value == 0.0) {
            return null;
        }

        return round($value, 7);
    }

    /**
     * "www.example.org" becomes "https://www.example.org". Null if not http(s).
     */
    protected function normalizeUrl($value)
    {
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $value = 'https://' . $value;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || !filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }

        return $value;
    }

    protected function addLog($type, $rowNumber, $title, $message)
    {
        $this->counts[$type]++;

        if (count($this->log) < self::LOG_LIMIT) {
            $this->log[] = [
                'row' => $rowNumber,
                'type' => $type,
                'title' => $title !== null ? mb_substr($title, 0, 120) : null,
                'message' => $message,
            ];
        }
    }

    //
    // Template
    //

    /**
     * Example CSV for new POIs: every column (id left empty) + EXAMPLE_ROWS. Semicolon-separated with
     * a UTF-8 BOM, so Excel with Italian settings opens it in columns and with the
     * right accents.
     */
    public static function templateCsv()
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        $fields = array_merge(['id'], array_keys(self::FIELDS));
        fputcsv($handle, $fields, ';', '"', '');

        foreach (self::EXAMPLE_ROWS as $example) {
            $row = [];
            foreach ($fields as $field) {
                $row[] = PoiCsvExporter::protect($field, $example[$field] ?? '');
            }
            fputcsv($handle, $row, ';', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
