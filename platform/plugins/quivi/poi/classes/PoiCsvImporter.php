<?php namespace Quivi\Poi\Classes;

use Carbon\Carbon;
use Db;
use Illuminate\Support\Str;
use Quivi\Poi\Models\Poi;
use Quivi\Poi\Models\PoiImport;
use RuntimeException;
use Throwable;

/**
 * Imports a CSV file of new POIs into a PoiImport batch.
 *
 * - Only inserts: rows matching an existing POI (same id_opendata, or same
 *   dedupe key = title + coordinates / city) are skipped as duplicates, never
 *   updated.
 * - Invalid rows are skipped and logged; valid rows are inserted in a single
 *   transaction, so a crash leaves no partial batch.
 * - Every inserted POI gets import_id = batch id (see PoiImport::rollback()).
 *
 * The accepted columns are FIELDS; docs/import-poi-csv.md documents them and
 * docs/esempio-import-poi.csv is templateCsv().
 */
class PoiCsvImporter
{
    /**
     * Max entries kept in the batch log (errors, duplicates, warnings).
     */
    const LOG_LIMIT = 5000;

    const INSERT_CHUNK = 500;

    /**
     * Max bytes of TEXT columns (descr, image_url, tickets_info, booking_info).
     */
    const TEXT_MAX_BYTES = 65535;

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
        'fulladdress' => ['label' => 'Indirizzo completo', 'aliases' => ['indirizzo_completo'], 'max' => 255],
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
        'id_opendata' => ['label' => 'Identificativo esterno', 'aliases' => ['identificativo', 'uri'], 'max' => 255],
        'code' => ['label' => 'Codice', 'aliases' => ['codice'], 'max' => 255],
    ];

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
        $this->counts = ['rows' => 0, 'created' => 0, 'duplicate' => 0, 'error' => 0, 'warning' => 0];
        $this->seenOpendata = [];
        $this->seenDedupe = [];
        $this->pending = [];
        $this->now = Carbon::now();

        $import->status = PoiImport::STATUS_RUNNING;
        $import->started_at = $this->now;
        $import->finished_at = null;
        $import->message = null;
        $import->forceSave();

        try {
            $this->loadKnownValues();

            Db::transaction(function () {
                $this->processFile($this->import->getFileLocalPath());
            });

            $import->status = PoiImport::STATUS_COMPLETED;
        }
        catch (Throwable $e) {
            $import->status = PoiImport::STATUS_FAILED;
            $import->message = $e instanceof RuntimeException ? $e->getMessage() : 'Errore imprevisto: ' . $e->getMessage();
            // The transaction was rolled back: nothing was created.
            $this->counts['created'] = 0;
            if (!$e instanceof RuntimeException) {
                traceLog($e);
            }
        }

        $import->rows_total = $this->counts['rows'];
        $import->created_count = $this->counts['created'];
        $import->duplicate_count = $this->counts['duplicate'];
        $import->error_count = $this->counts['error'];
        $import->warning_count = $this->counts['warning'];
        $import->log = $this->log;
        $import->finished_at = Carbon::now();
        $import->forceSave();

        if ($this->counts['created']) {
            Poi::flushFilterOptionsCache();
        }

        return $import;
    }

    //
    // File reading
    //

    protected function processFile($path)
    {
        if (!$path || !is_readable($path)) {
            throw new RuntimeException('File CSV non trovato.');
        }

        $encoding = $this->detectEncoding($path);
        $this->import->encoding = $encoding;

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
        foreach (self::FIELDS as $field => $definition) {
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

        if (!in_array('title', $columns, true)) {
            $read = array_map(function ($header) {
                return '"' . mb_strimwidth(trim($header), 0, 60, '...') . '"';
            }, array_slice($headers, 0, 10));

            throw new RuntimeException(
                'Manca la colonna obbligatoria "title" (o "titolo"/"nome"). Controlla che la prima riga contenga '
                . 'le intestazioni e che il separatore sia corretto. Intestazioni lette: ' . implode(', ', $read) . '.'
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
            $data[$field] = $this->cleanString($values[$index] ?? null);
        }

        $title = $data['title'] ?? null;
        $errors = [];

        // Extra empty cells (e.g. "a;b;c;;" saved by Excel) are harmless.
        $extra = array_slice($values, count($headers));
        if (array_filter($extra, function ($value) {
            return trim($value) !== '';
        })) {
            $errors[] = sprintf(
                'la riga ha %d colonne, l\'intestazione %d: controlla separatore e virgolette',
                count($values),
                count($headers)
            );
        }
        else {
            $errors = $this->validate($data);
        }

        if ($errors) {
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

            if (!mb_check_encoding($value, 'UTF-8')) {
                $errors[] = sprintf('"%s" contiene caratteri non validi', $field);
                continue;
            }

            if (isset($definition['max']) && mb_strlen($value) > $definition['max']) {
                $errors[] = sprintf('"%s" supera i %d caratteri', $field, $definition['max']);
            }

            if (!empty($definition['text']) && strlen($value) > self::TEXT_MAX_BYTES) {
                $errors[] = sprintf('"%s" è troppo lungo (max circa 64.000 caratteri)', $field);
            }

            if (!empty($definition['url'])) {
                $url = $this->normalizeUrl($value);
                if ($url === null) {
                    $errors[] = sprintf('"%s" non è un indirizzo web valido (%s)', $field, $value);
                } else {
                    $data[$field] = $url;
                }
            }
        }

        if (isset($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = sprintf('email non valida (%s)', $data['email']);
        }

        if (isset($data['category_app'])) {
            $category = PoiCategories::canonicalName($data['category_app']);
            if ($category === null) {
                $errors[] = sprintf('categoria "%s" non riconosciuta (vedi l\'elenco delle categorie)', $data['category_app']);
            } else {
                $data['category_app'] = $category;
            }
        }

        if (isset($data['scheda_type'])) {
            $schedaType = strtolower($data['scheda_type']);
            if (!array_key_exists($schedaType, (new Poi)->getSchedaTypeOptions())) {
                $errors[] = sprintf('tipo scheda "%s" non valido (base, unlockable, livemuseum, community)', $data['scheda_type']);
            } else {
                $data['scheda_type'] = $schedaType;
            }
        }

        $hasLat = isset($data['lat']);
        $hasLng = isset($data['lng']);

        if ($hasLat || $hasLng) {
            $lat = $hasLat ? $this->coordinate($data['lat'], 90) : null;
            $lng = $hasLng ? $this->coordinate($data['lng'], 180) : null;

            if (!$hasLat || !$hasLng) {
                $errors[] = 'servono sia la latitudine sia la longitudine';
            } elseif ($lat === null) {
                $errors[] = sprintf('latitudine non valida (%s): usa un numero tra -90 e 90, es. 45,4642', $data['lat']);
            } elseif ($lng === null) {
                $errors[] = sprintf('longitudine non valida (%s): usa un numero tra -180 e 180, es. 9,1900', $data['lng']);
            } else {
                $data['lat'] = $lat;
                $data['lng'] = $lng;
            }
        } elseif (!isset($data['city'])) {
            $errors[] = 'servono le coordinate (lat/lng) oppure almeno la città, per riconoscere i duplicati';
        }

        return $errors;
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

        foreach (['region' => 'Regione', 'province' => 'Provincia'] as $field => $label) {
            if (!isset($data[$field])) {
                continue;
            }

            $key = mb_strtolower($data[$field]);
            if (isset($this->knownValues[$field][$key])) {
                $data[$field] = $this->knownValues[$field][$key];
            } else {
                $warnings[] = sprintf(
                    '%s "%s" non usata da nessun altro POI: controlla che sia scritta come le altre (es. nome completo, non la sigla)',
                    $label,
                    $data[$field]
                );
            }
        }

        if (!isset($data['fulladdress'])) {
            $parts = array_filter([
                $data['address'] ?? null,
                $data['city'] ?? null,
                $data['province'] ?? null,
                $data['region'] ?? null,
            ]);
            $data['fulladdress'] = $parts ? mb_substr(implode(' - ', $parts), 0, 255) : null;
        }

        return $warnings;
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
        $row['location'] = $lat !== null && $lng !== null
            ? Db::raw(sprintf('ST_SRID(POINT(%.7F, %.7F), 4326)', $lng, $lat))
            : null;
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

    protected function cleanString($value)
    {
        if ($value === null) {
            return null;
        }

        $value = trim(str_replace("\r\n", "\n", (string) $value));

        return $value === '' ? null : $value;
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
     * Example CSV: every accepted column + EXAMPLE_ROWS. Semicolon-separated with
     * a UTF-8 BOM, so Excel with Italian settings opens it in columns and with the
     * right accents.
     */
    public static function templateCsv()
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        $fields = array_keys(self::FIELDS);
        fputcsv($handle, $fields, ';', '"', '');

        foreach (self::EXAMPLE_ROWS as $example) {
            $row = [];
            foreach ($fields as $field) {
                $row[] = $example[$field] ?? '';
            }
            fputcsv($handle, $row, ';', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
