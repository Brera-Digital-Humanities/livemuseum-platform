<?php namespace Quivi\Poi\Classes;

use Carbon\Carbon;
use Db;
use Quivi\Poi\Models\Poi;
use RuntimeException;
use ZipArchive;

/**
 * Exports every POI in the CSV format read by PoiCsvImporter: the file can be edited
 * and imported back with PoiImport::MODE_UPDATE, which overwrites the POIs by id.
 *
 * Importing the file without touching it changes nothing: the importer compares each
 * cell with poiValue(), the same value written here.
 */
class PoiCsvExporter
{
    const CHUNK = 1000;

    /**
     * Texts a spreadsheet would change just by opening and saving the file: formulas
     * ("=...", "+39 ...", "- ..."), leading zeros ("00184"), long numbers, numbers and
     * dates ("12/3", "1.200", "4 novembre"). They are written with an apostrophe before
     * them, removed again by the importer.
     */
    const RISKY_TEXT = '~^\'*(?:'
        . '[=+\-@]'
        . '|0\d+$'
        . '|\d{12,}$'
        . '|\d+(?:[.,/:\-]\d+)+$'
        . '|\d+e\+?\d+$'
        . '|\d{1,2}[ /\-](?:gen|feb|mar|apr|mag|giu|lug|ago|set|ott|nov|dic)\p{L}*(?:[ /\-]\d{2,4})?$'
        . ')~iuD';

    /**
     * Columns a spreadsheet can read as numbers or dates without losing anything.
     */
    const PLAIN_COLUMNS = ['id', 'lat', 'lng', 'updated_at'];

    /**
     * Column order of the file.
     */
    public static function columns()
    {
        return array_merge(['id'], array_keys(PoiCsvImporter::FIELDS), ['updated_at']);
    }

    /**
     * ZIP with the CSV of every POI, as a temporary file the caller must delete: the
     * plain CSV is over 100 MB, more than an upload can carry back.
     *
     * @return string Path
     */
    public function createZip($csvName)
    {
        $csvPath = tempnam(sys_get_temp_dir(), 'poi-csv');
        $zipPath = tempnam(sys_get_temp_dir(), 'poi-zip');

        try {
            $handle = fopen($csvPath, 'w');
            $this->write($handle);
            if (!fclose($handle)) {
                throw new RuntimeException('Impossibile scrivere il file CSV.');
            }

            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true
                || !$zip->addFile($csvPath, $csvName)
                || !$zip->close()
            ) {
                throw new RuntimeException('Impossibile creare il file ZIP.');
            }
        }
        catch (\Throwable $e) {
            @unlink($zipPath);
            throw $e;
        }
        finally {
            @unlink($csvPath);
        }

        return $zipPath;
    }

    /**
     * Writes every POI that is not deleted. @return int Rows written
     */
    public function write($handle)
    {
        $columns = static::columns();
        static::writeHeader($handle, $columns);

        $rows = 0;
        $lastId = 0;

        do {
            // By primary key: the indexes starting with deleted_at mislead the optimizer.
            $pois = Db::table(Db::raw('quivi_poi_pois FORCE INDEX (PRIMARY)'))
                ->where('id', '>', $lastId)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get($columns);

            foreach ($pois as $poi) {
                static::writeRow($handle, $columns, $poi);
                $lastId = $poi->id;
                $rows++;
            }
        } while ($pois->count() === self::CHUNK);

        return $rows;
    }

    /**
     * Semicolon and UTF-8 BOM, so Excel with Italian settings opens the file in columns
     * and with the right accents.
     */
    public static function writeHeader($handle, array $columns)
    {
        fwrite($handle, "\xEF\xBB\xBF");
        static::writeCells($handle, $columns);
    }

    public static function writeRow($handle, array $columns, $poi)
    {
        static::writeCells($handle, array_map(function ($column) use ($poi) {
            return static::protect($column, (string) static::poiValue($column, $poi));
        }, $columns));
    }

    protected static function writeCells($handle, array $cells)
    {
        // Empty escape: RFC 4180, a quote inside a quoted field is written "".
        if (fputcsv($handle, $cells, ';', '"', '') === false) {
            throw new RuntimeException('Impossibile scrivere il file CSV: controlla lo spazio su disco del server.');
        }
    }

    /**
     * Adds the apostrophe to the texts in RISKY_TEXT.
     */
    public static function protect($column, $value)
    {
        return !in_array($column, self::PLAIN_COLUMNS, true) && preg_match(self::RISKY_TEXT, $value)
            ? "'" . $value
            : $value;
    }

    public static function unprotect($value)
    {
        return $value !== null && $value !== '' && $value[0] === "'" && preg_match(self::RISKY_TEXT, $value)
            ? substr($value, 1)
            : $value;
    }

    /**
     * Value of a POI column as it is read in the file. @return string|null
     */
    public static function poiValue($column, $poi)
    {
        $value = $poi->$column;

        // Empty means "made of the other columns": written out, it would become old as soon
        // as one of them is edited, and undo the new address when imported again
        if ($value === null || ($column === 'fulladdress' && $value === Poi::composeFullAddress((array) $poi))) {
            return null;
        }

        if ($column === 'lat' || $column === 'lng') {
            $value = number_format((float) $value, 7, ',', '');

            return rtrim(rtrim($value, '0'), ',');
        }

        if ($column === 'updated_at') {
            // With the "T" a spreadsheet leaves it as it is
            return Carbon::parse($value)->format('Y-m-d\TH:i:s');
        }

        if ($key = PoiCsvImporter::FIELDS[$column]['links'] ?? null) {
            $value = static::linksToText($value, $key);
        }

        return static::cleanText($value);
    }

    public static function cleanText($value)
    {
        $value = trim(str_replace("\r\n", "\n", (string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * One link per line: "Wikipedia https://it.wikipedia.org/wiki/...".
     */
    protected static function linksToText($json, $key)
    {
        $lines = [];
        foreach ((array) json_decode($json, true) as $link) {
            $lines[] = trim(($link[$key] ?? '') . ' ' . ($link['url'] ?? ''));
        }

        return implode("\n", array_filter($lines));
    }
}
