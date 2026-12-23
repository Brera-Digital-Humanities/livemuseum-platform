<?php namespace Quivi\Poi\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputArgument;

use Carbon\Carbon;
use Db;
use Illuminate\Support\Str;
use Quivi\Poi\Models\Poi;
use System\Models\File as SystemFile;
use Throwable;

class Sync extends Command
{
    protected $dbPath;

    protected $stats = [
        'files' => 0,
        'read' => 0,
        'created' => 0,
        'updated' => 0,
        'sources' => 0,
        'skipped' => 0,
    ];

    protected $preferredFiles = [
        'Chiese Italiane/vecchi/chiese_con_gps.json',
        'Chiese Italiane/CHIESE [25-05]/chiese_arricchite.json',
        'Beni Immobili/beni_immobili_v2.json',
        'Dati Wikidata/nuovi_wikidata_v3.json',
        'Luoghi della Cultura [10-05]/luoghi_cultura_v2.json',
    ];

    protected $poiByUri = [];

    protected $poiByDedupeKey = [];

    protected $sourceByKey = [];

    /**
     * IIIF manifest of a BeWeB building ("2" is the domain of the edifici di culto,
     * as in the immagini_iiif of the scraped records).
     */
    const BEWEB_MANIFEST_URL = 'https://beweb-iiif.chiesacattolica.it/manifests/2/%s/manifest.json';

    /**
     * Value of metadata.source.type of the photos copied by sync_beweb_images.
     */
    const BEWEB_FILE_SOURCE = 'beweb-iiif';

    /**
     * @var float|null End of the last request to BeWeB (see bewebRequest).
     */
    protected $bewebLastRequestAt;

    /**
     * @var string The console command name.
     *
     * php artisan Quivi.Poi:Sync db --filename="Chiese Italiane/CHIESE [25-05]/chiese_arricchite.json"
     * 
     * 
     * /usr/bin/php artisan Quivi.Poi:Sync db --all=1
     *
     * Photos of the BeWeB POIs from their IIIF manifests (see sync_beweb_images):
     * php artisan Quivi.Poi:Sync beweb_images -v
     */
    protected $name = 'Quivi.Poi:Sync';

    /**
     * @var string The console command description.
     */
    protected $description = 'Sync Poi DB';

    /**
     * Execute the console command.
     * @return void
     */
    public function handle()
    {
        if (method_exists($this, 'sync_'.$this->argument('type'))){
            $this->{'sync_'.$this->argument('type')}();
        } else {
            $this->output->writeln('SYNC TYPE not found');
        }

        $this->output->writeln('**********************************');
    }

    protected function sync_db(){
        $this->dbPath = storage_path('app/db');
        $files = $this->filesToImport();

        if (!$files) {
            $this->output->writeln('Missing filename or --all=1');
            die();
        }

        $this->primeCaches();

        foreach ($files as $file) {
            $this->importFile($file);
        }

        // Rows are written with Db::table(), so the model events don't fire.
        Poi::flushFilterOptionsCache();

        $this->output->writeln(sprintf(
            'POI import completed. files=%d read=%d created=%d updated=%d sources=%d skipped=%d',
            $this->stats['files'],
            $this->stats['read'],
            $this->stats['created'],
            $this->stats['updated'],
            $this->stats['sources'],
            $this->stats['skipped']
        ));
    }

    protected function sync_imageurls(){
        $limit = (int) $this->option('limit');
        $stats = [
            'processed' => 0,
            'downloaded' => 0,
            'skipped' => 0,
            'failed' => 0,
            'already_attached' => 0,
        ];

        $attachmentType = (new Poi)->getMorphClass();

        $query = Db::table('quivi_poi_pois as poi')
            ->leftJoin('system_files as image', function ($join) use ($attachmentType) {
                // attachment_id is a varchar: CONCAT() keeps the comparison on its index
                $join->on('image.attachment_id', '=', Db::raw('CONCAT(poi.id)'))
                    ->where('image.attachment_type', '=', $attachmentType)
                    ->where('image.field', '=', 'image');
            })
            ->select('poi.id', 'poi.title', 'poi.image_url')
            ->whereNull('poi.deleted_at')
            ->whereNotNull('poi.image_url')
            ->where('poi.image_url', '<>', '')
            ->whereNull('image.id')
            ->orderBy('poi.id');

        $this->output->writeln('Syncing POI images from image_url');

        $lastId = 0;
        while (true) {
            $rows = (clone $query)
                ->where('poi.id', '>', $lastId)
                ->limit(100)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                if ($limit > 0 && $stats['processed'] >= $limit) {
                    break 2;
                }

                $lastId = (int) $row->id;
                $stats['processed']++;

                $poi = Poi::find((int) $row->id);
                if (!$poi) {
                    $stats['skipped']++;
                    continue;
                }

                if ($poi->image) {
                    $stats['already_attached']++;
                    continue;
                }

                $urls = $this->poiImageSyncCandidateUrls($row->image_url, $poi->raw_data ?? null);
                if (!$urls) {
                    $stats['skipped']++;
                    $this->writeImageSyncSkip($row->id, 'invalid URL');
                    continue;
                }

                try {
                    $result = $this->downloadAndAttachFirstPoiImage($poi, $urls);
                } catch (Throwable $e) {
                    $stats['failed']++;
                    $this->writeImageSyncSkip($row->id, $e->getMessage());
                    continue;
                }

                if ($result['ok']) {
                    $stats['downloaded']++;
                    if ($this->isImageSyncVerbose()) {
                        $this->output->writeln(sprintf('  downloaded #%d %s', $row->id, $result['path']));
                    }
                } else {
                    $stats['skipped']++;
                    $this->writeImageSyncSkip($row->id, $result['reason']);
                }

                if ($stats['processed'] % 100 === 0) {
                    $this->output->writeln(sprintf(
                        '  processed=%d downloaded=%d skipped=%d failed=%d',
                        $stats['processed'],
                        $stats['downloaded'],
                        $stats['skipped'],
                        $stats['failed']
                    ));
                }
            }
        }

        $this->output->writeln(sprintf(
            'POI image sync completed. processed=%d downloaded=%d skipped=%d failed=%d already_attached=%d',
            $stats['processed'],
            $stats['downloaded'],
            $stats['skipped'],
            $stats['failed'],
            $stats['already_attached']
        ));
    }


    /**
     * Photos of the BeWeB POIs (source "BeWeb - Beni architettonici Chiesa Cattolica")
     * from their IIIF manifest. The links in the records (VisualizzaImmagine.do) don't
     * work when called directly, so the photos are copied to the uploads disk: the
     * first one as the cover ("image"), the others in "gallery". Title of the file = the
     * caption, if the manifest has one; description = origin and copyright.
     * The old copies of the links (visualizzaimmagine.jpg) are deleted after the new
     * ones are saved. Without photos in the manifest, a copy already attached is kept
     * and a BeWeB link that was never copied is removed from image_url (it's broken).
     *
     * One request at a time, --sleep seconds apart (default 1), not to overload BeWeB:
     * about 2.5 days for all the POIs. It can be stopped and run again: the POIs
     * already copied or without photos are skipped (--force=1 does them again),
     * --from-id starts from a POI.
     *
     * php artisan Quivi.Poi:Sync beweb_images [--ids=6,7] [--from-id=1000] [--limit=100]
     *     [--force=1] [--dry-run=1] [--sleep=1] [-v]
     */
    protected function sync_beweb_images()
    {
        $limit = (int) $this->option('limit');
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('ids')))));
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $stats = array_fill_keys(['processed', 'copied', 'partial', 'files', 'deleted', 'kept', 'cleared', 'no_photos', 'failed', 'skipped'], 0);

        $query = Db::table('quivi_poi_pois')
            ->select('id', 'image_url')
            ->where('source', 'like', 'BeWeb%')
            ->whereNull('deleted_at')
            ->orderBy('id');

        if ($ids) {
            $query->whereIn('id', $ids);
        }

        $this->output->writeln(sprintf(
            'Syncing BeWeB photos from IIIF%s%s',
            $dryRun ? ' (dry run: nothing is downloaded or changed)' : '',
            $force ? ' (force)' : ''
        ));

        $lastId = max(0, (int) $this->option('from-id') - 1);
        while (true) {
            $rows = (clone $query)->where('id', '>', $lastId)->limit(100)->get();
            if ($rows->isEmpty()) {
                break;
            }

            $done = $force ? [] : $this->bewebDonePoiIds($rows);

            foreach ($rows as $row) {
                if ($limit > 0 && $stats['processed'] >= $limit) {
                    break 2;
                }

                $lastId = (int) $row->id;
                if (isset($done[$lastId])) {
                    $stats['skipped']++;
                    continue;
                }

                $stats['processed']++;

                try {
                    $poi = Poi::find($lastId);
                    $result = $poi
                        ? $this->syncBewebPoiImages($poi, $dryRun)
                        : ['status' => 'failed', 'reason' => 'POI not found'];
                } catch (Throwable $e) {
                    $result = ['status' => 'failed', 'reason' => $e->getMessage()];
                }

                $stats[$result['status']]++;
                $stats['files'] += $result['files'] ?? 0;
                $stats['deleted'] += $result['deleted'] ?? 0;

                // Always shown: these POIs can be done again with --ids=... --force=1
                if (in_array($result['status'], ['failed', 'partial'], true)) {
                    $this->output->writeln(sprintf('  %s #%d: %s', $result['status'], $lastId, $result['reason'] ?? ''));
                } elseif ($this->isImageSyncVerbose()) {
                    $this->output->writeln(sprintf(
                        '  #%d %s%s',
                        $lastId,
                        $result['status'],
                        isset($result['files']) ? sprintf(' files=%d deleted=%d', $result['files'], $result['deleted'] ?? 0) : ''
                    ));
                }

                if ($stats['processed'] % 50 === 0) {
                    $this->output->writeln($this->bewebStatsLine($stats, $lastId));
                }
            }
        }

        $this->output->writeln('BeWeB photo sync completed. ' . $this->bewebStatsLine($stats, $lastId));
    }

    protected function bewebStatsLine(array $stats, $lastId)
    {
        $parts = [];
        foreach ($stats as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        return implode(' ', $parts) . ' last_id=' . $lastId;
    }

    /**
     * POIs of $rows with nothing left to do: photos already copied from IIIF, or no
     * photo and no link (a previous run found none in the manifest).
     *
     * @return array POI id => true
     */
    protected function bewebDonePoiIds($rows)
    {
        $files = Db::table('system_files')
            ->where('attachment_type', (new Poi)->getMorphClass())
            ->whereIn('attachment_id', $rows->pluck('id')->map(fn($id) => (string) $id)->all())
            ->whereIn('field', ['image', 'gallery'])
            ->select('attachment_id', 'metadata')
            ->get();

        $withFiles = [];
        $done = [];
        foreach ($files as $file) {
            $withFiles[(int) $file->attachment_id] = true;
            if ($this->isBewebCopyMetadata($file->metadata)) {
                $done[(int) $file->attachment_id] = true;
            }
        }

        foreach ($rows as $row) {
            if (!isset($withFiles[(int) $row->id]) && trim((string) $row->image_url) === '') {
                $done[(int) $row->id] = true;
            }
        }

        return $done;
    }

    protected function isBewebCopyMetadata($metadata)
    {
        $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;

        return is_array($metadata) && ($metadata['source']['type'] ?? null) === self::BEWEB_FILE_SOURCE;
    }

    /**
     * Copy made from a link of the source: by this sync, or by sync_imageurls from a
     * VisualizzaImmagine.do link. Files uploaded in other ways are never deleted.
     */
    protected function isBewebSourceCopy(SystemFile $file)
    {
        return $this->isBewebCopyMetadata($file->metadata)
            || strtolower((string) $file->file_name) === 'visualizzaimmagine.jpg';
    }

    /**
     * @return array status (copied, partial, kept, cleared, no_photos, failed),
     *     files created, files deleted, reason
     */
    protected function syncBewebPoiImages(Poi $poi, $dryRun = false)
    {
        $bewebId = $this->bewebId($poi);
        if (!$bewebId) {
            return ['status' => 'failed', 'reason' => 'BeWeB id not found'];
        }

        $manifestUrl = sprintf(self::BEWEB_MANIFEST_URL, rawurlencode($bewebId));
        $manifest = $this->fetchBewebManifest($manifestUrl);
        if (!$manifest['ok']) {
            return ['status' => 'failed', 'reason' => 'manifest: ' . $manifest['reason']];
        }

        $files = SystemFile::where('attachment_type', $poi->getMorphClass())
            ->where('attachment_id', (string) $poi->id)
            ->whereIn('field', ['image', 'gallery'])
            ->orderBy('id')
            ->get();
        $images = $manifest['images'];

        if (!$images) {
            // Copies of photos that the manifest doesn't list: they work, they stay
            if ($files->isNotEmpty()) {
                return ['status' => 'kept'];
            }

            if (stripos((string) $poi->image_url, 'beweb.chiesacattolica.it') === false) {
                return ['status' => 'no_photos'];
            }

            if (!$dryRun) {
                Db::table('quivi_poi_pois')->where('id', $poi->id)->update(['image_url' => null]);
            }

            return ['status' => 'cleared'];
        }

        if ($dryRun) {
            return ['status' => 'copied', 'files' => count($images), 'deleted' => 0];
        }

        // A cover uploaded in other ways stays: then the first photo goes in the gallery
        $covers = $files->where('field', 'image');
        $replaceCover = $covers->every(fn($file) => $this->isBewebSourceCopy($file));
        $credits = $this->bewebCredits($manifest['data'], $manifestUrl);

        $created = [];
        $errors = [];
        foreach ($images as $number => $image) {
            $field = $number === 1 && $replaceCover ? 'image' : 'gallery';
            $result = $this->copyBewebImage($poi, $image, $number, $field, $credits, $manifestUrl);
            if ($result['ok']) {
                $created[] = $result['file'];
            } else {
                $errors[] = 'photo ' . $number . ': ' . $result['reason'];
            }
        }

        if (!$created) {
            return ['status' => 'failed', 'reason' => implode('; ', array_slice($errors, 0, 3))];
        }

        // The old copies go only now that the new ones are saved
        $coverCreated = collect($created)->contains(fn($file) => $file->field === 'image');
        $deleted = 0;
        foreach ($files as $file) {
            if (($file->field === 'gallery' || $coverCreated) && $this->isBewebSourceCopy($file)) {
                $file->delete();
                $deleted++;
            }
        }

        // The working link of the cover instead of VisualizzaImmagine.do
        if ($coverCreated && isset($images[1]) && stripos((string) $poi->image_url, 'beweb.chiesacattolica.it') !== false) {
            Db::table('quivi_poi_pois')->where('id', $poi->id)->update(['image_url' => $images[1]['url']]);
        }

        return [
            'status' => $errors ? 'partial' : 'copied',
            'files' => count($created),
            'deleted' => $deleted,
            'reason' => implode('; ', array_slice($errors, 0, 3)),
        ];
    }

    protected function bewebId(Poi $poi)
    {
        $raw = $poi->getRawDataArray() ?: [];
        $id = trim((string) ($raw['beweb_id'] ?? ''));
        if ($id !== '' && ctype_digit($id)) {
            return $id;
        }

        foreach ([$poi->id_opendata, $poi->code, $raw['uri'] ?? null] as $value) {
            if (preg_match('~edificio[/-](\d+)~', (string) $value, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * Runs a request to BeWeB at least --sleep seconds after the end of the previous one.
     */
    protected function bewebRequest(callable $request)
    {
        $sleep = $this->option('sleep');
        $sleep = $sleep === null || $sleep === '' ? 1.0 : max(0.0, (float) $sleep);

        if ($this->bewebLastRequestAt !== null) {
            $wait = $this->bewebLastRequestAt + $sleep - microtime(true);
            if ($wait > 0) {
                usleep((int) round($wait * 1000000));
            }
        }

        try {
            return $request();
        } finally {
            $this->bewebLastRequestAt = microtime(true);
        }
    }

    /**
     * Photos of a IIIF (Presentation 2) manifest, numbered from 1 in its order.
     * A manifest that doesn't exist (404) has no photos.
     *
     * @return array ok, data (the manifest), images: number => url, caption
     */
    protected function fetchBewebManifest($url)
    {
        $response = $this->bewebRequest(function () use ($url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_USERAGENT => 'LiveMuseum POI image sync/1.0',
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            return compact('body', 'status', 'error');
        });

        if ($response['status'] === 404) {
            return ['ok' => true, 'data' => [], 'images' => []];
        }

        if ($response['body'] === false || $response['status'] < 200 || $response['status'] >= 300) {
            return ['ok' => false, 'reason' => $response['error'] ?: 'HTTP ' . $response['status']];
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            return ['ok' => false, 'reason' => 'not JSON'];
        }

        $images = [];
        foreach ($data['sequences'][0]['canvases'] ?? [] as $canvas) {
            $url = $this->iiifImageUrl($canvas['images'][0]['resource'] ?? null);
            if ($url) {
                $images[count($images) + 1] = [
                    'url' => $url['full'],
                    'download' => $url['download'],
                    'service' => $url['service'],
                    'caption' => $this->iiifCaption($canvas),
                ];
            }
        }

        return ['ok' => true, 'data' => $data, 'images' => $images];
    }

    /**
     * URL of the whole image, and of the one to download: not larger than
     * POI_IMAGE_RESIZE_MAX_DIMENSION, asked to the IIIF Image API.
     */
    protected function iiifImageUrl($resource)
    {
        if (!is_array($resource)) {
            return null;
        }

        $service = rtrim((string) ($resource['service']['@id'] ?? ''), '/');
        $full = (string) ($resource['@id'] ?? '');
        if ($full === '' && $service !== '') {
            $full = $service . '/full/full/0/default.jpg';
        }

        if (!$this->isDownloadableImageUrl($full)) {
            return null;
        }

        $download = $full;
        $width = (int) ($resource['width'] ?? 0);
        $height = (int) ($resource['height'] ?? 0);
        $max = $this->imageResizeMaxDimension();

        if ($service !== '' && max($width, $height) > $max) {
            $size = $width >= $height ? $max . ',' : ',' . $max;
            $download = $service . '/full/' . $size . '/0/default.jpg';
        }

        return ['full' => $full, 'download' => $download, 'service' => $service ?: null];
    }

    /**
     * Caption of a photo, if the manifest has one: BeWeB labels them only "p. 1", "p. 2".
     */
    protected function iiifCaption(array $canvas)
    {
        $candidates = [$canvas['label'] ?? null, $canvas['description'] ?? null];
        foreach ($canvas['metadata'] ?? [] as $item) {
            $label = strtolower((string) $this->iiifText($item['label'] ?? null));
            if (in_array($label, ['didascalia', 'descrizione', 'titolo', 'soggetto', 'caption', 'description', 'title'], true)) {
                $candidates[] = $item['value'] ?? null;
            }
        }

        foreach ($candidates as $candidate) {
            $text = $this->iiifText($candidate);
            if ($text !== null && !preg_match('/^(p|pag|page|img|immagine|foto)?\.?\s*\d+$/i', $text)) {
                return Str::limit($text, 250, '…');
            }
        }

        return null;
    }

    /**
     * Origin and copyright of the photos of a manifest, as plain text: attribution,
     * metadata (provenance, rights of use, record) and the manifest itself.
     */
    protected function bewebCredits(array $manifest, $manifestUrl)
    {
        $lines = [];

        if ($attribution = $this->iiifText($manifest['attribution'] ?? null)) {
            $lines[] = 'Fonte: ' . $attribution;
        }

        foreach ($manifest['metadata'] ?? [] as $item) {
            $label = $this->iiifText($item['label'] ?? null);
            $value = $this->iiifText($item['value'] ?? null);
            // The title is the POI's, the date is not about the rights
            if ($label && $value && !in_array(strtolower($label), ['titolo', 'data di pubblicazione'], true)) {
                $lines[] = $label . ': ' . $value;
            }
        }

        // BeWeB puts its home page here: shown only without a license in the metadata
        $license = $this->iiifText($manifest['license'] ?? null);
        if ($license && stripos(implode("\n", $lines), 'licen') === false) {
            $lines[] = 'Licenza: ' . $license;
        }

        $lines[] = 'Manifest IIIF: ' . $manifestUrl;

        return implode("\n", $lines);
    }

    /**
     * Plain text of a IIIF value (string, list, or {"@value"}): links as "text (url)".
     */
    protected function iiifText($value)
    {
        if (is_array($value)) {
            if (isset($value['@value'])) {
                return $this->iiifText($value['@value']);
            }

            foreach ($value as $item) {
                $text = $this->iiifText($item);
                if ($text !== null) {
                    return $text;
                }
            }

            return null;
        }

        if (!is_scalar($value)) {
            return null;
        }

        $html = preg_replace_callback('~<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>~is', function ($matches) {
            $text = trim(strip_tags($matches[2]));
            $url = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return $text === '' || $text === $url ? $url : $text . ' (' . $url . ')';
        }, (string) $value);

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : $text;
    }

    /**
     * Downloads photo $number of the manifest and saves it as a file of the POI.
     *
     * @return array ok, file or reason
     */
    protected function copyBewebImage(Poi $poi, array $image, $number, $field, $credits, $manifestUrl)
    {
        $download = $this->bewebRequest(fn() => $this->downloadImageUrl($image['download']));
        if (!$download['ok']) {
            return $download;
        }

        $tempPath = $download['path'];

        try {
            $info = $this->downloadedImageInfo($tempPath, $download['content_type']);
            if (!$info['ok']) {
                return $info;
            }

            $prepared = $this->prepareDownloadedImageForAttach($tempPath, $info);
            if (!$prepared['ok']) {
                return $prepared;
            }

            if ($prepared['changed']) {
                $info = $this->downloadedImageInfo($tempPath, null);
                if (!$info['ok']) {
                    return $info;
                }
            }

            $name = Str::slug($poi->title ?: 'poi-' . $poi->id) ?: 'poi-' . $poi->id;

            $file = new SystemFile;
            $file->is_public = true;
            $file->fromFile($tempPath, substr($name, 0, 170) . '-' . $number . '.' . $info['extension']);
            $file->title = $image['caption'];
            $file->description = $credits;
            $file->sort_order = $number;
            $file->metadata = [
                'source' => [
                    'type' => self::BEWEB_FILE_SOURCE,
                    'manifest' => $manifestUrl,
                    'image' => $image['url'],
                    // Position in the manifest: the API keeps the picture ids with it
                    'number' => $number,
                    'copied_at' => Carbon::now()->toIso8601String(),
                ],
            ];
            // Not $poi->image()->add(): it would delete the old cover without its file
            $file->attachment_type = $poi->getMorphClass();
            $file->attachment_id = (string) $poi->id;
            $file->field = $field;
            $file->save();

            return ['ok' => true, 'file' => $file];
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    protected function sync_none(){}


    /**
     * Get the console command arguments.
     * @return array
     */
    protected function getArguments()
    {
        return [
            ['type', InputArgument::OPTIONAL, 'Sync type', 'none'],
        ];
    }

    /**
     * Get the console command options.
     * @return array
     */
    protected function getOptions()
    {
        return [
            ['all', null, InputOption::VALUE_OPTIONAL, 'sync all (optional)', null],
            ['filename', null, InputOption::VALUE_OPTIONAL, 'get file name'],
            ['limit', null, InputOption::VALUE_OPTIONAL, 'limit imported records per file', null],
            ['ids', null, InputOption::VALUE_OPTIONAL, 'beweb_images: only these POI ids (comma separated)', null],
            ['from-id', null, InputOption::VALUE_OPTIONAL, 'beweb_images: start from this POI id', null],
            ['force', null, InputOption::VALUE_OPTIONAL, 'beweb_images: copy again the POIs already done', null],
            ['dry-run', null, InputOption::VALUE_OPTIONAL, 'beweb_images: read the manifests, change nothing', null],
            ['sleep', null, InputOption::VALUE_OPTIONAL, 'beweb_images: seconds between two requests to BeWeB (default 1)', null],
        ];
    }

    protected function filesToImport()
    {
        if ($this->option('filename')) {
            $file = $this->resolveJsonPath($this->option('filename'));

            return $file ? [$file] : [];
        }

        if (!$this->option('all')) {
            return [];
        }

        $files = [];
        foreach ($this->preferredFiles as $relativePath) {
            $file = $this->resolveJsonPath($relativePath);
            if ($file) {
                $files[] = $file;
            } else {
                $this->output->writeln('Preferred file not found: ' . $relativePath);
            }
        }

        return $files;
    }

    protected function resolveJsonPath($filename)
    {
        $filename = trim($filename);
        $path = $filename;

        if (!$this->isAbsolutePath($path)) {
            $path = $this->dbPath . '/' . ltrim($filename, '/');
        }

        $realDbPath = realpath($this->dbPath);
        $realPath = realpath($path);

        if (!$realPath || !$realDbPath || strpos($realPath, $realDbPath) !== 0 || strtolower(pathinfo($realPath, PATHINFO_EXTENSION)) !== 'json') {
            return null;
        }

        return $realPath;
    }

    protected function isAbsolutePath($path)
    {
        return isset($path[0]) && $path[0] === '/';
    }

    protected function importFile($file)
    {
        $relativeFile = $this->relativePath($file);
        $this->stats['files']++;
        $this->output->writeln('Importing ' . $relativeFile);

        $count = 0;
        $limit = (int) $this->option('limit');
        foreach ($this->jsonRecords($file) as $record) {
            $count++;
            $this->stats['read']++;

            if (!is_array($record)) {
                $this->stats['skipped']++;
                continue;
            }

            $this->importRecord($record, $relativeFile);

            if ($count % 1000 === 0) {
                $this->output->writeln('  processed ' . $count);
            }

            if ($limit > 0 && $count >= $limit) {
                break;
            }
        }

        $this->output->writeln('Imported records from file: ' . $count);
    }

    protected function jsonRecords($file)
    {
        $handle = fopen($file, 'r');
        if (!$handle) {
            return;
        }

        $buffer = '';
        $depth = 0;
        $inString = false;
        $escape = false;
        $started = false;

        while (!feof($handle)) {
            $chunk = fread($handle, 8192);
            $length = strlen($chunk);

            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];

                if (!$started) {
                    if ($char === '{') {
                        $started = true;
                        $depth = 1;
                        $buffer = '{';
                    }
                    continue;
                }

                $buffer .= $char;

                if ($escape) {
                    $escape = false;
                    continue;
                }

                if ($char === '\\' && $inString) {
                    $escape = true;
                    continue;
                }

                if ($char === '"') {
                    $inString = !$inString;
                    continue;
                }

                if ($inString) {
                    continue;
                }

                if ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $record = json_decode($buffer, true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            yield $record;
                        } else {
                            $this->stats['skipped']++;
                            $this->output->writeln('Invalid JSON record skipped in ' . $this->relativePath($file) . ': ' . json_last_error_msg());
                        }

                        $buffer = '';
                        $started = false;
                        $inString = false;
                        $escape = false;
                    }
                }
            }
        }

        fclose($handle);
    }

    protected function importRecord(array $record, $relativeFile)
    {
        $data = $this->mapRecord($record, $relativeFile);

        if (!$data['id_opendata'] && !$data['dedupe_key']) {
            $this->stats['skipped']++;
            return;
        }

        $poi = $this->findExistingPoi($data);
        $now = Carbon::now();

        if ($poi) {
            $merged = $this->mergePoiData((array) $poi, $data);
            $merged['updated_at'] = $now;
            $merged['imported_at'] = $now;
            Db::table('quivi_poi_pois')->where('id', $poi->id)->update($merged);
            $poiId = $poi->id;
            $this->rememberPoi($poiId, $data);
            $this->stats['updated']++;
        } else {
            $data['created_at'] = $now;
            $data['updated_at'] = $now;
            $data['imported_at'] = $now;
            $poiId = Db::table('quivi_poi_pois')->insertGetId($data);
            $this->rememberPoi($poiId, $data);
            $this->stats['created']++;
        }

        $this->upsertSource($poiId, $data['source'], $relativeFile, $data['id_opendata'], $record);
    }

    protected function mapRecord(array $record, $relativeFile)
    {
        $uri = $this->cleanString($record['uri'] ?? $record['identificativo'] ?? null);
        $title = $this->cleanString($record['nome'] ?? $record['denominazione_beweb'] ?? null);
        $type = $this->cleanString($record['tipologia'] ?? $record['tipo'] ?? $record['qualificazione'] ?? null);
        $category = $this->cleanString($record['categoria_app'] ?? null);
        $address = $this->cleanString($record['indirizzo'] ?? null);
        $city = $this->cleanString($record['comune'] ?? null);
        $province = $this->cleanString($record['provincia'] ?? null);
        $region = $this->cleanString($record['regione'] ?? null);
        $lat = $this->coordinate($record['latitudine'] ?? null, -90, 90);
        $lng = $this->coordinate($record['longitudine'] ?? null, -180, 180);
        $description = $this->description($record);
        $source = $this->sourceName($record, $relativeFile);
        $sourceFile = $relativeFile;

        $data = [
            'id_opendata' => $uri,
            'code' => $this->code($record, $uri, $title),
            'title' => $title,
            'slug' => $title ? Str::slug($title) : null,
            'type' => $type,
            'category_app' => $category,
            'scheda_type' => 'base',
            'fulladdress' => $this->fullAddress($address, $city, $province, $region),
            'address' => $address,
            'city' => $city,
            'province' => $province,
            'region' => $region,
            'zipcode' => $this->cleanString($record['cap'] ?? $record['zipcode'] ?? null),
            'lat' => $lat,
            'lng' => $lng,
            'descr' => $description,
            'image_url' => $this->imageUrl($record),
            'phone' => $this->cleanString($record['telefono'] ?? null),
            'email' => $this->cleanString($record['email'] ?? null),
            'website' => $this->cleanString($record['sito_web'] ?? $record['link_wikipedia'] ?? null),
            'opening_hours' => $this->jsonValue($record['orari'] ?? null),
            'tickets_info' => $this->cleanString($record['biglietto'] ?? null),
            'booking_info' => $this->cleanString($record['prenotazione'] ?? null),
            'source' => $source,
            'source_file' => $sourceFile,
            'dedupe_key' => $this->dedupeKey($title, $lat, $lng, $city),
            'raw_data' => $this->jsonValue($record),
        ];

        if ($lat !== null && $lng !== null) {
            $data['location'] = Db::raw('ST_SRID(POINT(' . $lng . ', ' . $lat . '), 4326)');
        }

        return $data;
    }

    protected function findExistingPoi(array $data)
    {
        if ($data['id_opendata']) {
            if (isset($this->poiByUri[$data['id_opendata']])) {
                return Db::table('quivi_poi_pois')->where('id', $this->poiByUri[$data['id_opendata']])->first();
            }

            $sourceKey = $this->sourceKey($data['source'], $data['id_opendata']);
            if (isset($this->sourceByKey[$sourceKey])) {
                return Db::table('quivi_poi_pois')->where('id', $this->sourceByKey[$sourceKey]['poi_id'])->first();
            }
        }

        if ($data['dedupe_key'] && isset($this->poiByDedupeKey[$data['dedupe_key']])) {
            return Db::table('quivi_poi_pois')->where('id', $this->poiByDedupeKey[$data['dedupe_key']])->first();
        }

        return null;
    }

    protected function mergePoiData(array $existing, array $incoming)
    {
        $merged = [];
        $columns = [
            'id_opendata',
            'code',
            'title',
            'slug',
            'type',
            'category_app',
            'scheda_type',
            'fulladdress',
            'address',
            'city',
            'province',
            'region',
            'zipcode',
            'lat',
            'lng',
            'descr',
            'image_url',
            'phone',
            'email',
            'website',
            'opening_hours',
            'tickets_info',
            'booking_info',
            'source',
            'source_file',
            'dedupe_key',
            'raw_data',
        ];

        // A place added by a user keeps its origin, even when the open data describe it too
        if (Poi::isFromUser($existing['source'] ?? null, $existing['import_id'] ?? null)) {
            $columns = array_diff($columns, ['source', 'source_file']);
        }

        foreach ($columns as $column) {
            if (!array_key_exists($column, $incoming)) {
                continue;
            }

            $current = $existing[$column] ?? null;
            $next = $incoming[$column];

            if ($this->shouldReplace($column, $current, $next)) {
                $merged[$column] = $next;
            }
        }

        if (array_key_exists('location', $incoming) && ($this->emptyValue($existing['location'] ?? null) || $this->shouldReplaceCoordinate($existing, $incoming))) {
            $merged['location'] = $incoming['location'];
        }

        return $merged;
    }

    protected function shouldReplace($column, $current, $next)
    {
        if ($next === null || $next === '') {
            return false;
        }

        if ($this->emptyValue($current)) {
            return true;
        }

        if ($column === 'descr') {
            return strlen((string) $next) > strlen((string) $current);
        }

        if ($column === 'category_app') {
            return $current === 'Altro' && $next !== 'Altro';
        }

        if (in_array($column, ['lat', 'lng'], true)) {
            return false;
        }

        if (in_array($column, ['raw_data', 'source_file', 'source'], true)) {
            return true;
        }

        return false;
    }

    protected function shouldReplaceCoordinate(array $existing, array $incoming)
    {
        return $this->emptyValue($existing['lat'] ?? null)
            && $this->emptyValue($existing['lng'] ?? null)
            && !$this->emptyValue($incoming['lat'] ?? null)
            && !$this->emptyValue($incoming['lng'] ?? null);
    }

    protected function upsertSource($poiId, $source, $sourceFile, $uri, array $record)
    {
        if (!$uri) {
            return;
        }

        $now = Carbon::now();
        $payload = $this->jsonValue($record);
        $key = $this->sourceKey($source, $uri);
        $existing = $this->sourceByKey[$key] ?? null;

        if ($existing) {
            Db::table('quivi_poi_sources')->where('id', $existing['id'])->update([
                'poi_id' => $poiId,
                'source_file' => $sourceFile,
                'payload' => $payload,
                'updated_at' => $now,
            ]);
        } else {
            Db::table('quivi_poi_sources')->insert([
                'poi_id' => $poiId,
                'source' => $source,
                'source_file' => $sourceFile,
                'uri' => $uri,
                'payload' => $payload,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->stats['sources']++;
        }

        $this->sourceByKey[$key] = [
            'id' => $existing ? $existing['id'] : (int) Db::getPdo()->lastInsertId(),
            'poi_id' => $poiId,
        ];
    }

    protected function primeCaches()
    {
        $this->output->writeln('Loading existing POI keys');

        Db::table('quivi_poi_pois')
            ->select('id', 'id_opendata', 'dedupe_key')
            ->orderBy('id')
            ->chunk(5000, function ($rows) {
                foreach ($rows as $row) {
                    if ($row->id_opendata) {
                        $this->poiByUri[$row->id_opendata] = $row->id;
                    }
                    if ($row->dedupe_key) {
                        $this->poiByDedupeKey[$row->dedupe_key] = $row->id;
                    }
                }
            });

        Db::table('quivi_poi_sources')
            ->select('id', 'poi_id', 'source', 'uri')
            ->orderBy('id')
            ->chunk(5000, function ($rows) {
                foreach ($rows as $row) {
                    if ($row->uri) {
                        $this->sourceByKey[$this->sourceKey($row->source, $row->uri)] = [
                            'id' => $row->id,
                            'poi_id' => $row->poi_id,
                        ];
                    }
                }
            });

        $this->output->writeln(sprintf(
            'Loaded keys. uri=%d dedupe=%d sources=%d',
            count($this->poiByUri),
            count($this->poiByDedupeKey),
            count($this->sourceByKey)
        ));
    }

    protected function rememberPoi($poiId, array $data)
    {
        if ($data['id_opendata']) {
            $this->poiByUri[$data['id_opendata']] = $poiId;
        }
        if ($data['dedupe_key']) {
            $this->poiByDedupeKey[$data['dedupe_key']] = $poiId;
        }
    }

    protected function sourceKey($source, $uri)
    {
        return md5((string) $source . '|' . (string) $uri);
    }

    protected function description(array $record)
    {
        $fields = [
            'descrizione',
            'wikipedia_extract',
            'descrizione_beweb',
            'descrizione_wikidata',
            'notizie_storiche',
        ];

        $best = null;
        foreach ($fields as $field) {
            $value = $this->cleanString($record[$field] ?? null);
            if ($value && (!$best || strlen($value) > strlen($best))) {
                $best = $value;
            }
        }

        return $best;
    }

    protected function imageUrl(array $record)
    {
        $image = $this->cleanString($record['immagine'] ?? $record['immagine_commons'] ?? null);
        if ($image) {
            return $image;
        }

        if (!empty($record['immagini']) && is_array($record['immagini'])) {
            foreach ($record['immagini'] as $item) {
                if (is_string($item)) {
                    return $this->cleanString($item);
                }
                if (is_array($item)) {
                    $candidate = $this->cleanString($item['url'] ?? $item['src'] ?? null);
                    if ($candidate) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    protected function cleanImageSourceUrl($url)
    {
        $url = $this->cleanString($url);
        if (!$url) {
            return null;
        }

        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        }

        $url = $this->commonsImageDownloadUrl($url);

        return $url;
    }

    protected function poiImageSyncCandidateUrls($primaryUrl, $rawData = null)
    {
        $urls = [];
        $this->appendImageSyncCandidateUrl($urls, $primaryUrl);

        foreach ($this->rawDataImageUrls($rawData) as $url) {
            $this->appendImageSyncCandidateUrl($urls, $url);
        }

        return $urls;
    }

    protected function appendImageSyncCandidateUrl(array &$urls, $url)
    {
        $url = $this->cleanImageSourceUrl($url);
        if (!$this->isDownloadableImageUrl($url)) {
            return;
        }

        if ($this->isCommonsSpecialFilePathUrl($url)) {
            foreach ($this->commonsImageWidths() as $width) {
                $this->appendUniqueImageSyncUrl($urls, $this->commonsImageDownloadUrl($url, $width));
            }

            return;
        }

        $this->appendUniqueImageSyncUrl($urls, $url);
    }

    protected function appendUniqueImageSyncUrl(array &$urls, $url)
    {
        if (!$this->isDownloadableImageUrl($url) || in_array($url, $urls, true)) {
            return;
        }

        $urls[] = $url;
    }

    protected function rawDataImageUrls($rawData)
    {
        if (!$rawData) {
            return [];
        }

        if (is_string($rawData)) {
            $rawData = json_decode($rawData, true);
        }

        if (!is_array($rawData)) {
            return [];
        }

        $urls = [
            $rawData['immagine'] ?? null,
            $rawData['immagine_commons'] ?? null,
        ];

        foreach (['immagini', 'immagini_iiif'] as $field) {
            if (empty($rawData[$field]) || !is_array($rawData[$field])) {
                continue;
            }

            foreach ($rawData[$field] as $item) {
                if (is_string($item)) {
                    $urls[] = $item;
                    continue;
                }

                if (is_array($item)) {
                    $urls[] = $item['url'] ?? $item['src'] ?? $item['image'] ?? $item['immagine'] ?? null;
                }
            }
        }

        return $urls;
    }

    protected function isCommonsSpecialFilePathUrl($url)
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        return $host === 'commons.wikimedia.org' && strpos($path, '/wiki/Special:FilePath/') !== false;
    }

    protected function commonsImageDownloadUrl($url, $width = null)
    {
        $parts = parse_url($url);
        if (!$this->isCommonsSpecialFilePathUrl($url)) {
            return $url;
        }

        $host = $parts['host'] ?? 'commons.wikimedia.org';
        $path = $parts['path'] ?? '';
        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        if ($width !== null || empty($query['width'])) {
            $query['width'] = (string) ($width ?: $this->commonsImageWidth());
        }

        $rebuilt = ($parts['scheme'] ?? 'https') . '://' . $host . $path;
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        if ($queryString !== '') {
            $rebuilt .= '?' . $queryString;
        }
        if (!empty($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }

        return $rebuilt;
    }

    protected function isDownloadableImageUrl($url)
    {
        if (!$url) {
            return false;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');

        return in_array($scheme, ['http', 'https'], true) && !empty($parts['host']);
    }

    protected function downloadAndAttachPoiImage(Poi $poi, $url)
    {
        $download = $this->downloadImageUrl($url);
        if (!$download['ok']) {
            return $download;
        }

        $tempPath = $download['path'];

        try {
            $image = $this->downloadedImageInfo($tempPath, $download['content_type']);
            if (!$image['ok']) {
                return $image;
            }

            $prepared = $this->prepareDownloadedImageForAttach($tempPath, $image);
            if (!$prepared['ok']) {
                return $prepared;
            }

            if ($prepared['changed']) {
                $image = $this->downloadedImageInfo($tempPath, null);
                if (!$image['ok']) {
                    return $image;
                }
            }

            $filename = $this->poiImageFilename(
                $poi,
                $download['effective_url'] ?: $url,
                $image['extension']
            );

            $file = new SystemFile;
            $file->is_public = true;
            $file->fromFile($tempPath, $filename);
            $poi->image()->add($file);

            return [
                'ok' => true,
                'path' => $file->getPath(),
            ];
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    protected function downloadAndAttachFirstPoiImage(Poi $poi, array $urls)
    {
        $reasons = [];

        foreach ($urls as $url) {
            $result = $this->downloadAndAttachPoiImage($poi, $url);
            if ($result['ok']) {
                return $result;
            }

            if (($result['reason'] ?? null) === 'HTTP 429') {
                return $result;
            }

            $reasons[] = $this->shortImageSyncUrl($url) . ': ' . ($result['reason'] ?? 'download failed');
        }

        return [
            'ok' => false,
            'reason' => implode('; ', array_slice($reasons, 0, 3)) . (count($reasons) > 3 ? '; ...' : ''),
        ];
    }

    protected function downloadImageUrl($url)
    {
        $attempts = max(1, $this->imageHttp429Retries() + 1);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->throttleImageDownloadUrl($url);

            $result = function_exists('curl_init')
                ? $this->downloadImageUrlWithCurl($url)
                : $this->downloadImageUrlWithStreams($url);

            if (($result['ok'] ?? false) || ($result['reason'] ?? null) !== 'HTTP 429' || $attempt >= $attempts) {
                return $result;
            }

            sleep($this->imageHttp429SleepSeconds());
        }

        return ['ok' => false, 'reason' => 'download failed'];
    }

    protected function downloadImageUrlWithCurl($url)
    {
        $tempPath = temp_path('poi-image-' . uniqid('', true) . '.download');
        $handle = fopen($tempPath, 'w+b');
        if (!$handle) {
            return ['ok' => false, 'reason' => 'cannot create temp file'];
        }

        $maxBytes = $this->imageSourceDownloadMaxBytes();
        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_FILE => $handle,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_FAILONERROR => false,
            CURLOPT_USERAGENT => 'LiveMuseum POI image sync/1.0',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function ($resource, $downloadSize, $downloaded) use ($maxBytes) {
                return $downloaded > $maxBytes ? 1 : 0;
            },
        ]);

        if (defined('CURLOPT_PROTOCOLS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS')) {
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }

        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);

        curl_close($ch);
        fclose($handle);

        if (!$ok || $errno) {
            @unlink($tempPath);
            $reason = $errno === CURLE_ABORTED_BY_CALLBACK ? 'image exceeds max size' : trim($error);
            return ['ok' => false, 'reason' => $reason ?: 'download failed'];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            @unlink($tempPath);
            return ['ok' => false, 'reason' => 'HTTP ' . $httpCode];
        }

        clearstatcache(true, $tempPath);
        $size = is_file($tempPath) ? filesize($tempPath) : 0;
        if ($size <= 0) {
            @unlink($tempPath);
            return ['ok' => false, 'reason' => 'empty response'];
        }

        if ($size > $maxBytes) {
            @unlink($tempPath);
            return ['ok' => false, 'reason' => 'image exceeds max size'];
        }

        return [
            'ok' => true,
            'path' => $tempPath,
            'content_type' => $contentType,
            'effective_url' => $effectiveUrl,
        ];
    }

    protected function downloadImageUrlWithStreams($url)
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => 45,
                'follow_location' => 1,
                'max_redirects' => 5,
                'ignore_errors' => true,
                'header' => "User-Agent: LiveMuseum POI image sync/1.0\r\n",
            ],
        ]);

        $remote = @fopen($url, 'rb', false, $context);
        if (!$remote) {
            return ['ok' => false, 'reason' => 'download failed'];
        }

        $tempPath = temp_path('poi-image-' . uniqid('', true) . '.download');
        $local = fopen($tempPath, 'w+b');
        if (!$local) {
            fclose($remote);
            return ['ok' => false, 'reason' => 'cannot create temp file'];
        }

        $maxBytes = $this->imageSourceDownloadMaxBytes();
        $bytes = 0;
        while (!feof($remote)) {
            $chunk = fread($remote, 8192);
            if ($chunk === false) {
                fclose($remote);
                fclose($local);
                @unlink($tempPath);
                return ['ok' => false, 'reason' => 'download failed'];
            }

            $bytes += strlen($chunk);
            if ($bytes > $maxBytes) {
                fclose($remote);
                fclose($local);
                @unlink($tempPath);
                return ['ok' => false, 'reason' => 'image exceeds max size'];
            }

            fwrite($local, $chunk);
        }

        $meta = stream_get_meta_data($remote);
        fclose($remote);
        fclose($local);

        $headers = $meta['wrapper_data'] ?? [];
        $status = $this->httpStatusFromHeaders($headers);
        if ($status < 200 || $status >= 300) {
            @unlink($tempPath);
            return ['ok' => false, 'reason' => 'HTTP ' . $status];
        }

        if ($bytes <= 0) {
            @unlink($tempPath);
            return ['ok' => false, 'reason' => 'empty response'];
        }

        return [
            'ok' => true,
            'path' => $tempPath,
            'content_type' => $this->httpHeaderValue($headers, 'content-type'),
            'effective_url' => $url,
        ];
    }

    protected function prepareDownloadedImageForAttach($path, array $image)
    {
        $maxBytes = $this->imageDownloadMaxBytes();
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : 0;
        $needsResize = $size > $maxBytes;
        $needsConversion = !empty($image['requires_conversion']);

        if (!$needsResize && !$needsConversion) {
            return ['ok' => true, 'changed' => false];
        }

        if (!$this->canResizeDownloadedImageMime($image['mime'])) {
            return [
                'ok' => false,
                'reason' => $needsResize ? 'image exceeds max size' : 'unsupported image type ' . $image['mime'],
            ];
        }

        if (class_exists('\Imagick')) {
            $result = $this->resizeDownloadedImageWithImagick($path, $maxBytes);
            if ($result['ok']) {
                return $result;
            }
        }

        $result = $this->resizeDownloadedImageWithGd($path, $image['mime'], $maxBytes);
        if ($result['ok']) {
            return $result;
        }

        return [
            'ok' => false,
            'reason' => $needsResize ? 'image exceeds max size after resize' : 'unsupported image type ' . $image['mime'],
        ];
    }

    protected function resizeDownloadedImageWithImagick($path, $maxBytes)
    {
        try {
            $source = new \Imagick($path);
            if ($source->getNumberImages() > 1) {
                $source->setIteratorIndex(0);
            }
            $source = $source->getImage();
            if (method_exists($source, 'autoOrient')) {
                $source->autoOrient();
            }

            $width = max(1, $source->getImageWidth());
            $height = max(1, $source->getImageHeight());
            $baseDimension = min(max($width, $height), $this->imageResizeMaxDimension());
            $quality = $this->imageResizeQuality();
            $minDimension = $this->imageResizeMinDimension();
            $resizedPath = temp_path('poi-image-resized-' . uniqid('', true) . '.jpg');

            for ($attempt = 0; $attempt < 8; $attempt++) {
                $targetDimension = max($minDimension, (int) round($baseDimension * pow(0.82, $attempt)));
                $targetQuality = max($this->imageResizeMinQuality(), $quality - ($attempt * 4));
                $image = clone $source;

                if (max($width, $height) > $targetDimension) {
                    if ($width >= $height) {
                        $targetWidth = $targetDimension;
                        $targetHeight = max(1, (int) round($height * ($targetDimension / $width)));
                    } else {
                        $targetHeight = $targetDimension;
                        $targetWidth = max(1, (int) round($width * ($targetDimension / $height)));
                    }
                    $image->thumbnailImage($targetWidth, $targetHeight, true);
                }

                $image->setImageBackgroundColor('white');
                if (method_exists($image, 'setImageAlphaChannel') && defined('\Imagick::ALPHACHANNEL_REMOVE')) {
                    $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
                }
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality($targetQuality);
                $image->writeImage($resizedPath);
                $image->clear();
                $image->destroy();

                clearstatcache(true, $resizedPath);
                if (is_file($resizedPath) && filesize($resizedPath) > 0 && filesize($resizedPath) <= $maxBytes) {
                    $source->clear();
                    $source->destroy();
                    return $this->replaceDownloadedImage($path, $resizedPath);
                }
            }

            if (is_file($resizedPath)) {
                @unlink($resizedPath);
            }
            $source->clear();
            $source->destroy();
        } catch (Throwable $e) {
            if (isset($resizedPath) && is_file($resizedPath)) {
                @unlink($resizedPath);
            }
        }

        return ['ok' => false, 'changed' => false];
    }

    protected function resizeDownloadedImageWithGd($path, $mime, $maxBytes)
    {
        $source = $this->createGdImageFromFile($path, $mime);
        if (!$source) {
            return ['ok' => false, 'changed' => false];
        }

        $width = imagesx($source);
        $height = imagesy($source);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($source);
            return ['ok' => false, 'changed' => false];
        }

        $baseDimension = min(max($width, $height), $this->imageResizeMaxDimension());
        $quality = $this->imageResizeQuality();
        $minDimension = $this->imageResizeMinDimension();
        $resizedPath = temp_path('poi-image-resized-' . uniqid('', true) . '.jpg');

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $targetDimension = max($minDimension, (int) round($baseDimension * pow(0.82, $attempt)));
            $scale = min(1, $targetDimension / max($width, $height));
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            $targetQuality = max($this->imageResizeMinQuality(), $quality - ($attempt * 4));

            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
            if (!$canvas) {
                continue;
            }

            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
            imagejpeg($canvas, $resizedPath, $targetQuality);
            imagedestroy($canvas);

            clearstatcache(true, $resizedPath);
            if (is_file($resizedPath) && filesize($resizedPath) > 0 && filesize($resizedPath) <= $maxBytes) {
                imagedestroy($source);
                return $this->replaceDownloadedImage($path, $resizedPath);
            }
        }

        imagedestroy($source);
        if (is_file($resizedPath)) {
            @unlink($resizedPath);
        }

        return ['ok' => false, 'changed' => false];
    }

    protected function createGdImageFromFile($path, $mime)
    {
        switch ($this->normalizeContentType($mime)) {
            case 'image/jpeg':
                return function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : null;
            case 'image/png':
                return function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : null;
            case 'image/gif':
                return function_exists('imagecreatefromgif') ? @imagecreatefromgif($path) : null;
            case 'image/webp':
                return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null;
            case 'image/avif':
                return function_exists('imagecreatefromavif') ? @imagecreatefromavif($path) : null;
        }

        return null;
    }

    protected function replaceDownloadedImage($path, $replacementPath)
    {
        if (@rename($replacementPath, $path)) {
            return ['ok' => true, 'changed' => true];
        }

        if (@copy($replacementPath, $path)) {
            @unlink($replacementPath);
            return ['ok' => true, 'changed' => true];
        }

        @unlink($replacementPath);

        return ['ok' => false, 'changed' => false];
    }

    protected function downloadedImageInfo($path, $contentType = null)
    {
        $info = @getimagesize($path);
        if (!$info || empty($info['mime'])) {
            return ['ok' => false, 'reason' => 'not an image'];
        }

        $mime = $this->normalizeContentType($info['mime'] ?: $contentType);
        $extension = $this->imageExtensionForMime($mime);
        if (!$extension) {
            if (!$this->canResizeDownloadedImageMime($mime)) {
                return ['ok' => false, 'reason' => 'unsupported image type ' . $mime];
            }

            $extension = 'jpg';
        }

        return [
            'ok' => true,
            'mime' => $mime,
            'extension' => $extension,
            'requires_conversion' => !$this->imageExtensionForMime($mime),
        ];
    }

    protected function canResizeDownloadedImageMime($mime)
    {
        $mime = $this->normalizeContentType($mime);

        if (class_exists('\Imagick')) {
            return in_array($mime, [
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
                'image/avif',
                'image/tiff',
                'image/x-tiff',
                'image/bmp',
                'image/x-ms-bmp',
            ], true);
        }

        $gdMap = [
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif',
            'image/webp' => 'imagecreatefromwebp',
            'image/avif' => 'imagecreatefromavif',
        ];

        return isset($gdMap[$mime]) && function_exists($gdMap[$mime]);
    }

    protected function imageExtensionForMime($mime)
    {
        $map = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
        ];

        return $map[$this->normalizeContentType($mime)] ?? null;
    }

    protected function poiImageFilename(Poi $poi, $url, $extension)
    {
        $path = parse_url((string) $url, PHP_URL_PATH);
        $basename = $path ? rawurldecode(basename($path)) : '';
        $name = pathinfo($basename, PATHINFO_FILENAME);

        if (!$name || strtolower($name) === 'filepath') {
            $name = $poi->title ?: 'poi-' . $poi->id;
        }

        $slug = Str::slug($name) ?: 'poi-' . $poi->id;

        return substr($slug, 0, 180) . '.' . $extension;
    }

    protected function imageDownloadMaxBytes()
    {
        $maxMb = (int) env('POI_IMAGE_DOWNLOAD_MAX_MB', env('PICTURE_UPLOAD_MAX_MB', 10));

        return max(1, $maxMb) * 1024 * 1024;
    }

    protected function imageSourceDownloadMaxBytes()
    {
        $targetMb = (int) env('POI_IMAGE_DOWNLOAD_MAX_MB', env('PICTURE_UPLOAD_MAX_MB', 10));
        $maxMb = (int) env('POI_IMAGE_SOURCE_DOWNLOAD_MAX_MB', max($targetMb, 40));

        return max(1, $maxMb) * 1024 * 1024;
    }

    protected function commonsImageWidth()
    {
        return max(320, (int) env('POI_COMMONS_IMAGE_WIDTH', 1600));
    }

    protected function commonsImageWidths()
    {
        $configured = trim((string) env('POI_COMMONS_IMAGE_WIDTHS', ''));
        if ($configured !== '') {
            $widths = array_map('intval', preg_split('/\s*,\s*/', $configured));
        } else {
            $widths = [$this->commonsImageWidth(), 1200, 900, 640];
        }

        $widths = array_values(array_unique(array_filter($widths, function ($width) {
            return $width >= 320;
        })));

        rsort($widths, SORT_NUMERIC);

        return $widths ?: [$this->commonsImageWidth()];
    }

    protected function imageResizeMaxDimension()
    {
        return max(640, (int) env('POI_IMAGE_RESIZE_MAX_DIMENSION', 1800));
    }

    protected function imageResizeMinDimension()
    {
        return max(320, (int) env('POI_IMAGE_RESIZE_MIN_DIMENSION', 640));
    }

    protected function imageResizeQuality()
    {
        return min(95, max(50, (int) env('POI_IMAGE_RESIZE_QUALITY', 82)));
    }

    protected function imageResizeMinQuality()
    {
        return min($this->imageResizeQuality(), max(40, (int) env('POI_IMAGE_RESIZE_MIN_QUALITY', 64)));
    }

    protected function imageHttp429Retries()
    {
        return max(0, (int) env('POI_IMAGE_HTTP_429_RETRIES', 1));
    }

    protected function imageHttp429SleepSeconds()
    {
        return max(1, (int) env('POI_IMAGE_HTTP_429_SLEEP_SECONDS', 2));
    }

    protected function throttleImageDownloadUrl($url)
    {
        $delayMs = $this->imageDownloadThrottleMs($url);
        if ($delayMs <= 0) {
            return;
        }

        static $lastByHost = [];

        $host = strtolower(parse_url((string) $url, PHP_URL_HOST) ?: 'default');
        $now = microtime(true);
        if (isset($lastByHost[$host])) {
            $elapsedMs = ($now - $lastByHost[$host]) * 1000;
            if ($elapsedMs < $delayMs) {
                usleep((int) (($delayMs - $elapsedMs) * 1000));
            }
        }

        $lastByHost[$host] = microtime(true);
    }

    protected function imageDownloadThrottleMs($url)
    {
        $host = strtolower(parse_url((string) $url, PHP_URL_HOST) ?: '');
        if (in_array($host, ['commons.wikimedia.org', 'upload.wikimedia.org'], true)) {
            return max(0, (int) env('POI_COMMONS_THROTTLE_MS', 350));
        }

        return max(0, (int) env('POI_IMAGE_DOWNLOAD_THROTTLE_MS', 0));
    }

    protected function normalizeContentType($contentType)
    {
        return strtolower(trim(explode(';', (string) $contentType)[0]));
    }

    protected function httpStatusFromHeaders(array $headers)
    {
        $status = 0;
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/i', (string) $header, $matches)) {
                $status = (int) $matches[1];
            }
        }

        return $status ?: 200;
    }

    protected function httpHeaderValue(array $headers, $name)
    {
        $name = strtolower($name);
        $value = null;

        foreach ($headers as $header) {
            $parts = explode(':', (string) $header, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === $name) {
                $value = trim($parts[1]);
            }
        }

        return $value;
    }

    protected function writeImageSyncSkip($poiId, $reason)
    {
        if (!$this->isImageSyncVerbose()) {
            return;
        }

        $this->output->writeln(sprintf('  skipped #%d: %s', $poiId, $reason));
    }

    protected function isImageSyncVerbose()
    {
        return method_exists($this->output, 'isVerbose') && $this->output->isVerbose();
    }

    protected function shortImageSyncUrl($url)
    {
        $url = (string) $url;

        return strlen($url) > 120 ? substr($url, 0, 117) . '...' : $url;
    }

    protected function sourceName(array $record, $relativeFile)
    {
        $source = $this->cleanString($record['fonte'] ?? null);
        if ($source) {
            return $source;
        }

        $parts = explode('/', $relativeFile);
        return $parts[0] ?? 'Import JSON';
    }

    protected function code(array $record, $uri, $title)
    {
        $code = $this->cleanString($record['beweb_id'] ?? $record['wikidata_id'] ?? $record['identificativo'] ?? null);
        if ($code) {
            return $code;
        }

        if ($uri) {
            $path = trim(parse_url($uri, PHP_URL_PATH) ?: '', '/');
            if ($path) {
                return substr(Str::slug(str_replace('/', '-', $path)), 0, 255);
            }
        }

        return $title ? substr(Str::slug($title), 0, 255) : null;
    }

    protected function dedupeKey($title, $lat, $lng, $city)
    {
        return Poi::makeDedupeKey($title, $lat, $lng, $city);
    }

    protected function fullAddress($address, $city, $province, $region)
    {
        $parts = array_filter([$address, $city, $province, $region], function ($value) {
            return !$this->emptyValue($value);
        });

        return $parts ? implode(' - ', $parts) : null;
    }

    protected function coordinate($value, $min, $max)
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (float) str_replace(',', '.', (string) $value);
        if ($value < $min || $value > $max || $value == 0.0) {
            return null;
        }

        return round($value, 7);
    }

    protected function cleanString($value)
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }

        $value = trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $value = preg_replace('/\s+/u', ' ', $value);

        return $value === '' ? null : $value;
    }

    protected function jsonValue($value)
    {
        if ($value === null) {
            return null;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function emptyValue($value)
    {
        return $value === null || $value === '';
    }

    protected function relativePath($file)
    {
        $prefix = rtrim($this->dbPath, '/') . '/';

        return strpos($file, $prefix) === 0 ? substr($file, strlen($prefix)) : $file;
    }

}
