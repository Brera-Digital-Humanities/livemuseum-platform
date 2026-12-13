// Copies the images exported by export.py into the media library (S3 "media" disk).
// Fed to tinker inside the platform container (one statement per line). Two sources:
//   local folder (export.py default):
//     docker exec -i -e MEDIA_DIR=temp/wp-explorer-media livemuseum-platform php artisan tinker < tools/wp-explorer-export/upload_media.php
//   remote, without disk space (export.py --uploads-url): each file is downloaded in memory and sent to S3
//     docker exec -i -e MANIFEST=temp/wp-explorer-media.json livemuseum-platform php artisan tinker < tools/wp-explorer-export/upload_media.php
// Paths are relative to platform/storage. Files already on S3 are skipped, so it can be re-run.
// LIMIT=n stops after n files (for a test).
$limit = (int) getenv('LIMIT');
$library = \System\Classes\MediaLibrary::instance();
$sources = [];
if (getenv('MANIFEST')) { $sources = json_decode(file_get_contents(storage_path(getenv('MANIFEST'))), true)['files']; } else { $root = storage_path(getenv('MEDIA_DIR') ?: 'temp/wp-explorer-media'); foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) { $sources[ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/')] = $file->getPathname(); } }
$read = function ($source) { if (!preg_match('#^https?://#', $source)) { return file_get_contents($source); } $response = \Illuminate\Support\Facades\Http::timeout(120)->retry(3, 2000, null, false)->withHeaders(['User-Agent' => 'LiveMuseum media import'])->get($source); if (!$response->successful() || !str_starts_with((string) $response->header('Content-Type'), 'image/')) { throw new \RuntimeException('HTTP ' . $response->status() . ' ' . $response->header('Content-Type')); } return $response->body(); };
$uploaded = $skipped = $failed = 0;
foreach ($sources as $dest => $source) { if ($limit && $uploaded + $skipped + $failed >= $limit) break; $path = '/' . ltrim($dest, '/'); try { if ($library->exists($path)) { $skipped++; continue; } $library->put($path, $read($source)) ? $uploaded++ : $failed++; } catch (\Throwable $e) { $failed++; echo "UPLOAD ERROR $path: " . $e->getMessage() . "\n"; } }
echo "UPLOAD DONE uploaded=$uploaded skipped=$skipped failed=$failed\n";
