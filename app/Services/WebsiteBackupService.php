<?php

namespace App\Services;

use App\Models\Backup;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

class WebsiteBackupService
{
    public const BACKUPS_SUBDIR = 'backups';
    private const ZIP_FLUSH_INTERVAL = 400;

    public function __construct(
        protected DatabaseDumpService $databaseDumpService
    ) {}

    /**
     * Create a complete website + database backup archive ready for migration/redeployment.
     */
    public function createBackup(
        string $scope = Backup::SCOPE_FULL,
        bool $includeVendor = true,
        string $triggerType = Backup::TRIGGER_MANUAL,
        ?string $scheduleLabel = null,
        ?int $createdBy = null,
        ?string $note = null
    ): Backup {
        Backup::ensureSchema();

        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        if (! in_array($scope, [Backup::SCOPE_FULL, Backup::SCOPE_DATABASE, Backup::SCOPE_FILES], true)) {
            $scope = Backup::SCOPE_FULL;
        }

        $backupsDir = storage_path('app/' . self::BACKUPS_SUBDIR);
        if (! is_dir($backupsDir) && ! @mkdir($backupsDir, 0755, true) && ! is_dir($backupsDir)) {
            throw new RuntimeException("Unable to create backups storage directory: {$backupsDir}");
        }

        // Prevent web access if backups directory is somehow reachable
        $htaccessPath = $backupsDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (! file_exists($htaccessPath)) {
            @file_put_contents($htaccessPath, "Deny from all\n");
        }

        $useZip = class_exists(ZipArchive::class);
        $ext = $useZip ? 'zip' : 'tar.gz';

        $siteSlug = Str::slug((string) config('app.name', 'monologueedu'), '_') ?: 'monologueedu';
        $timestamp = now()->format('Y-m-d_H-i-s');
        $rand = strtolower(Str::random(6));
        $filename = "{$siteSlug}_{$scope}_{$timestamp}_{$rand}.{$ext}";
        $relativePath = self::BACKUPS_SUBDIR . '/' . $filename;
        $archiveFullPath = $backupsDir . DIRECTORY_SEPARATOR . $filename;

        $backup = Backup::create([
            'filename' => $filename,
            'disk_path' => $relativePath,
            'scope' => $scope,
            'trigger_type' => $triggerType,
            'schedule_label' => $scheduleLabel,
            'include_vendor' => $includeVendor,
            'note' => $note ? Str::limit(trim($note), 240, '') : null,
            'status' => Backup::STATUS_RUNNING,
            'local_exists' => false,
            'created_by' => $createdBy,
            'started_at' => now(),
        ]);

        $tempSqlPath = storage_path('app/' . self::BACKUPS_SUBDIR . '/.tmp_db_' . $backup->id . '_' . $rand . '.sql');
        $tablesCount = 0;
        $filesCount = 0;
        $dbSha256 = '';
        $dbDriver = config('database.default');

        try {
            // Step 1: Dump Database (for 'full' and 'database' scopes)
            if (in_array($scope, [Backup::SCOPE_FULL, Backup::SCOPE_DATABASE], true)) {
                $dumpMeta = $this->databaseDumpService->dumpToFile($tempSqlPath);
                $tablesCount = $dumpMeta['tables_count'];
                $dbSha256 = $dumpMeta['sha256'];
                $dbDriver = $dumpMeta['driver'];
            }

            // Step 2: Build Archive (.zip primary, .tar.gz fallback)
            if ($useZip) {
                $filesCount = $this->buildZipArchive(
                    $archiveFullPath,
                    $scope,
                    $includeVendor,
                    $tempSqlPath,
                    $backup,
                    $tablesCount,
                    $dbSha256,
                    $dbDriver
                );
            } else {
                $filesCount = $this->buildTarGzArchive(
                    $archiveFullPath,
                    $scope,
                    $includeVendor,
                    $tempSqlPath,
                    $backup,
                    $tablesCount,
                    $dbSha256,
                    $dbDriver
                );
            }

            if (! is_file($archiveFullPath)) {
                throw new RuntimeException('Backup archive file was not created on disk.');
            }

            $sizeBytes = (int) (@filesize($archiveFullPath) ?: 0);
            $archiveHash = hash_file('sha256', $archiveFullPath) ?: null;

            $backup->update([
                'size_bytes' => $sizeBytes,
                'files_count' => $filesCount,
                'tables_count' => $tablesCount,
                'checksum_sha256' => $archiveHash,
                'status' => Backup::STATUS_COMPLETED,
                'local_exists' => true,
                'completed_at' => now(),
                'error_message' => null,
            ]);

            return $backup->fresh();
        } catch (\Throwable $e) {
            Log::error('Website backup failed: ' . $e->getMessage(), [
                'backup_id' => $backup->id,
                'trace' => $e->getTraceAsString(),
            ]);

            if (is_file($archiveFullPath)) {
                @unlink($archiveFullPath);
            }

            $backup->update([
                'status' => Backup::STATUS_FAILED,
                'local_exists' => false,
                'error_message' => Str::limit($e->getMessage(), 1000),
                'completed_at' => now(),
            ]);

            throw $e;
        } finally {
            if (is_file($tempSqlPath)) {
                @unlink($tempSqlPath);
            }
        }
    }

    protected function buildZipArchive(
        string $zipPath,
        string $scope,
        bool $includeVendor,
        string $tempSqlPath,
        Backup $backup,
        int $tablesCount,
        string $dbSha256,
        string $dbDriver
    ): int {
        $zip = new ZipArchive();
        $res = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new RuntimeException("Could not create ZIP archive (ZipArchive error code: {$res}).");
        }

        $filesAdded = 0;

        try {
            // Add database SQL dump
            if (in_array($scope, [Backup::SCOPE_FULL, Backup::SCOPE_DATABASE], true) && is_file($tempSqlPath)) {
                $zip->addFile($tempSqlPath, 'database/database.sql');
                $filesAdded++;
            }

            // Add full website files
            if (in_array($scope, [Backup::SCOPE_FULL, Backup::SCOPE_FILES], true)) {
                $basePath = realpath(base_path()) ?: base_path();
                $filesToArchive = $this->collectWebsiteFiles($basePath, $includeVendor);

                $batchCounter = 0;
                foreach ($filesToArchive as [$fullPath, $relativeInZip]) {
                    if (! is_file($fullPath) || ! is_readable($fullPath)) {
                        continue;
                    }

                    $zip->addFile($fullPath, $relativeInZip);
                    $filesAdded++;
                    $batchCounter++;

                    // Re-open archive periodically to avoid OS open file descriptor limits (ulimit -n)
                    if ($batchCounter >= self::ZIP_FLUSH_INTERVAL) {
                        $zip->close();
                        $reopen = $zip->open($zipPath);
                        if ($reopen !== true) {
                            throw new RuntimeException("Failed to reopen ZIP archive during batch flush (code: {$reopen}).");
                        }
                        $batchCounter = 0;
                    }
                }
            }

            // Add manifest.json & RESTORE_DEPLOY_README.txt
            $manifest = $this->buildManifest($backup, $scope, $includeVendor, $tablesCount, $filesAdded, $dbSha256, $dbDriver);
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $zip->addFromString('RESTORE_DEPLOY_README.txt', $this->buildRestoreReadme($manifest));

            if (! $zip->close()) {
                throw new RuntimeException('ZipArchive failed to finalize and write the backup file.');
            }
        } catch (\Throwable $e) {
            @$zip->close();
            throw $e;
        }

        return $filesAdded;
    }

    /**
     * Pure-PHP .tar.gz fallback if ZipArchive extension is not enabled on a host.
     */
    protected function buildTarGzArchive(
        string $tarGzPath,
        string $scope,
        bool $includeVendor,
        string $tempSqlPath,
        Backup $backup,
        int $tablesCount,
        string $dbSha256,
        string $dbDriver
    ): int {
        if (! class_exists(\PharData::class)) {
            throw new RuntimeException('Neither PHP ZipArchive nor PharData extension is available on this server.');
        }

        $tarPath = preg_replace('/\.gz$/', '', $tarGzPath);
        if (is_file($tarPath)) {
            @unlink($tarPath);
        }

        $phar = new \PharData($tarPath);
        $filesAdded = 0;

        if (in_array($scope, [Backup::SCOPE_FULL, Backup::SCOPE_DATABASE], true) && is_file($tempSqlPath)) {
            $phar->addFile($tempSqlPath, 'database/database.sql');
            $filesAdded++;
        }

        if (in_array($scope, [Backup::SCOPE_FULL, Backup::SCOPE_FILES], true)) {
            $basePath = realpath(base_path()) ?: base_path();
            $filesToArchive = $this->collectWebsiteFiles($basePath, $includeVendor);
            foreach ($filesToArchive as [$fullPath, $relativeInZip]) {
                if (is_file($fullPath) && is_readable($fullPath)) {
                    $phar->addFile($fullPath, $relativeInZip);
                    $filesAdded++;
                }
            }
        }

        $manifest = $this->buildManifest($backup, $scope, $includeVendor, $tablesCount, $filesAdded, $dbSha256, $dbDriver);
        $phar->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $phar->addFromString('RESTORE_DEPLOY_README.txt', $this->buildRestoreReadme($manifest));

        $phar->compress(\Phar::GZ);
        unset($phar);
        @unlink($tarPath);

        return $filesAdded;
    }

    /**
     * Collect all website files to archive while cleanly excluding caches, logs, backups, node_modules, .git, and symlinks.
     *
     * @return array<int, array{0: string, 1: string}> List of [absolutePath, zipEntryPath]
     */
    protected function collectWebsiteFiles(string $basePath, bool $includeVendor): array
    {
        $files = [];
        $normalizedBase = rtrim(str_replace('\\', '/', $basePath), '/');

        $excludedTopDirs = [
            '.git',
            'node_modules',
            'deploy_dist',
            'deploy_upload',
            '.phpunit.cache',
            '.idea',
            '.vscode',
            '.fleet',
        ];
        if (! $includeVendor) {
            $excludedTopDirs[] = 'vendor';
        }

        $excludedPathPrefixes = [
            'storage/app/backups',
            'storage/app/private/backups',
            'storage/framework/cache',
            'storage/framework/sessions',
            'storage/framework/views',
            'storage/framework/testing',
            'storage/logs',
            'storage/pail',
            'public/storage', // Symlink - real files come from storage/app/public
        ];

        $directoryIterator = new RecursiveDirectoryIterator(
            $basePath,
            RecursiveDirectoryIterator::SKIP_DOTS
        );

        $filterIterator = new \RecursiveCallbackFilterIterator(
            $directoryIterator,
            function (SplFileInfo $current) use ($normalizedBase, $excludedTopDirs, $excludedPathPrefixes): bool {
                $full = $current->getPathname();
                if (is_link($full)) {
                    return false;
                }

                $normFull = str_replace('\\', '/', $full);
                if (! str_starts_with($normFull, $normalizedBase . '/')) {
                    return false;
                }

                $rel = substr($normFull, strlen($normalizedBase) + 1);
                $firstSegment = explode('/', $rel)[0] ?? '';

                if (in_array($firstSegment, $excludedTopDirs, true)) {
                    return false;
                }

                foreach ($excludedPathPrefixes as $prefix) {
                    if ($rel === $prefix || str_starts_with($rel, $prefix . '/')) {
                        return false;
                    }
                }

                // Skip compiled PHP cache files in bootstrap/cache (keep .gitignore)
                if (str_starts_with($rel, 'bootstrap/cache/') && str_ends_with($rel, '.php')) {
                    return false;
                }

                // Skip stray archive/dump files sitting at project root
                if (! str_contains($rel, '/') && preg_match('/\.(zip|sql|tar|gz|log)$/i', $rel)) {
                    return false;
                }

                return true;
            }
        );

        $iterator = new RecursiveIteratorIterator(
            $filterIterator,
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }

            $fullPath = $file->getPathname();
            $normFull = str_replace('\\', '/', $fullPath);
            $rel = substr($normFull, strlen($normalizedBase) + 1);

            // Preserve .env as .env.original inside the backup for safe cross-domain migration
            if ($rel === '.env') {
                $files[] = [$fullPath, 'website/.env.original'];
                continue;
            }

            $files[] = [$fullPath, 'website/' . $rel];
        }

        return $files;
    }

    protected function buildManifest(
        Backup $backup,
        string $scope,
        bool $includeVendor,
        int $tablesCount,
        int $filesCount,
        string $dbSha256,
        string $dbDriver
    ): array {
        return [
            'backup_id' => $backup->id,
            'filename' => $backup->filename,
            'scope' => $scope,
            'include_vendor' => $includeVendor,
            'trigger_type' => $backup->trigger_type,
            'schedule_label' => $backup->schedule_label,
            'app_name' => config('app.name', 'Monologue Edu'),
            'source_url' => config('app.url', ''),
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'database_driver' => $dbDriver,
            'tables_count' => $tablesCount,
            'files_count' => $filesCount,
            'database_sql_sha256' => $dbSha256,
            'created_at' => now()->toIso8601String(),
            'timezone' => config('app.timezone', 'Asia/Dhaka'),
        ];
    }

    protected function buildRestoreReadme(array $manifest): string
    {
        return implode("\n", [
            '======================================================================',
            '  ' . ($manifest['app_name'] ?? 'Monologue Edu') . ' — Full Website & Database Backup Package',
            '======================================================================',
            '',
            'Created At   : ' . ($manifest['created_at'] ?? ''),
            'Source URL   : ' . ($manifest['source_url'] ?? ''),
            'Backup Scope : ' . ($manifest['scope'] ?? 'full'),
            'DB Tables    : ' . ($manifest['tables_count'] ?? 0),
            'Files Count  : ' . ($manifest['files_count'] ?? 0),
            'Vendor Incl. : ' . (! empty($manifest['include_vendor']) ? 'YES' : 'NO (run composer install)'),
            '',
            '----------------------------------------------------------------------',
            'HOW TO DEPLOY THIS BACKUP TO A NEW DOMAIN / SERVER:',
            '----------------------------------------------------------------------',
            '1. Extract the contents of "website/" into your new domain public_html',
            '   (or server document root).',
            '2. Rename "website/.env.original" to ".env" (or copy ".env.example").',
            '   - IMPORTANT: Keep the same APP_KEY from .env.original so encrypted',
            '     settings (SMS tokens, Google credentials, etc.) continue working!',
            '   - Update APP_URL to your new domain (e.g. https://newdomain.com).',
            '   - Update DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD.',
            '3. Create a fresh MySQL database on the new server and import',
            '   "database/database.sql" via phpMyAdmin or mysql CLI.',
            '4. If vendor/ was excluded, run: composer install --no-dev --optimize-autoloader',
            '5. Run on the new server:',
            '     php artisan storage:link',
            '     php artisan optimize:clear',
            '6. Ensure storage/ and bootstrap/cache/ are writable (chmod -R 775).',
            '======================================================================',
            '',
        ]);
    }

    /**
     * Enforce local backup retention limit to prevent hosting disk exhaustion.
     */
    public function enforceLocalRetention(int $keepCount): int
    {
        $keepCount = max(1, $keepCount);

        $localBackups = Backup::where('status', Backup::STATUS_COMPLETED)
            ->where('local_exists', true)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        if ($localBackups->count() <= $keepCount) {
            return 0;
        }

        $deleted = 0;
        $toPrune = $localBackups->slice($keepCount);

        foreach ($toPrune as $oldBackup) {
            $path = $oldBackup->absoluteFilePath();
            if ($path && is_file($path)) {
                @unlink($path);
            }

            if ($oldBackup->google_drive_uploaded) {
                $oldBackup->update(['local_exists' => false]);
            } else {
                $oldBackup->delete();
            }
            $deleted++;
        }

        return $deleted;
    }

    /**
     * Delete local archive file for a single backup.
     */
    public function deleteLocalFile(Backup $backup): void
    {
        $path = $backup->absoluteFilePath();
        if ($path && is_file($path)) {
            @unlink($path);
        }
        $backup->update(['local_exists' => false]);
    }
}
