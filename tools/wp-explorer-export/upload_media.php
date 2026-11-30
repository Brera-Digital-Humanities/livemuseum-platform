// Copies the images exported by export.py into the media library (S3 "media" disk).
// Fed to tinker inside the platform container (one statement per line):
//   docker exec -i -e MEDIA_DIR=temp/wp-explorer-media livemuseum-platform php artisan tinker < tools/wp-explorer-export/upload_media.php
// MEDIA_DIR is relative to platform/storage. Files already on S3 are skipped, so it can be re-run.
// LIMIT=n uploads only the first n files (for a test).
$root = storage_path(getenv('MEDIA_DIR') ?: 'temp/wp-explorer-media');
$limit = (int) getenv('LIMIT');
$library = \System\Classes\MediaLibrary::instance();
$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
$uploaded = $skipped = $failed = 0;
foreach ($files as $file) { if ($limit && $uploaded + $skipped + $failed >= $limit) break; $path = '/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/'); try { if ($library->exists($path)) { $skipped++; continue; } $library->put($path, file_get_contents($file->getPathname())) ? $uploaded++ : $failed++; } catch (\Throwable $e) { $failed++; echo "UPLOAD ERROR $path: " . $e->getMessage() . "\n"; } }
echo "UPLOAD DONE uploaded=$uploaded skipped=$skipped failed=$failed\n";
