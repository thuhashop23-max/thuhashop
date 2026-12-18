<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;

class CloneWordPressToBeta extends Command
{
    protected $signature = 'wp:clone-beta
        {--step=inspect : inspect|files|db|rewrite|all}
        {--src-dir=/home/u825551938/domains/thuhashop.com/public_html : Source WordPress root (READ-ONLY)}
        {--dest-dir=/home/u825551938/domains/thuhashop.com/public_html/beta : Destination beta WordPress root}
        {--dest-host= : Destination DB host (defaults to source DB_HOST)}
        {--dest-db=u825551938_beta_wp : Destination DB name}
        {--dest-user=u825551938_beta_wp : Destination DB user}
        {--dest-pass= : Destination DB password}
        {--dest-url=https://beta.thuhashop.com : Target site URL}
        {--resume-db=1 : Skip tables whose schema & exact row count already match on beta}';

    protected $description = 'Safely clone live thuhashop.com WordPress site to beta.thuhashop.com (100% pure PHP, strictly read-only on source)';

    public function handle(): int
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $srcDir = rtrim((string) $this->option('src-dir'), '/');
        $destDir = rtrim((string) $this->option('dest-dir'), '/');
        $step = strtolower(trim((string) $this->option('step')));

        if ($srcDir === $destDir || ! str_ends_with($destDir, '/beta')) {
            $this->error("Safety abort: invalid src/dest paths ({$srcDir} -> {$destDir})");
            return Command::FAILURE;
        }

        $lockFile = storage_path('logs/wp-clone-beta.lock');
        $lockFp = @fopen($lockFile, 'c+');
        if ($lockFp && ! @flock($lockFp, LOCK_EX | LOCK_NB)) {
            $this->line('Another wp:clone-beta job is already running; exiting cleanly.');
            return Command::SUCCESS;
        }

        try {
            $wpConfig = $this->parseWpConfig($srcDir . '/wp-config.php');
            if (! $wpConfig) {
                $this->error("Could not parse source wp-config.php at {$srcDir}/wp-config.php");
                return Command::FAILURE;
            }

            $report = ['step' => $step, 'started_at' => now()->toIso8601String()];

            $steps = $step === 'all' ? ['files', 'db', 'rewrite'] : [$step];
            foreach ($steps as $s) {
                $report[$s] = match ($s) {
                    'inspect' => $this->runInspect($srcDir, $destDir, $wpConfig),
                    'files' => $this->runFiles($srcDir, $destDir, $wpConfig),
                    'db' => $this->runDbClone($wpConfig),
                    'rewrite' => $this->runRewrite($srcDir, $destDir, $wpConfig),
                    default => ['error' => "Unknown step: {$s}"],
                };
            }

            $report['finished_at'] = now()->toIso8601String();
            $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            @file_put_contents(storage_path("logs/wp-clone-beta-{$step}.json"), $json);
            $this->line($json);

            return Command::SUCCESS;
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    protected function runInspect(string $srcDir, string $destDir, array $wpConfig): array
    {
        $pdo = $this->connectSourceReadOnly($wpConfig);

        $tables = $pdo->prepare(
            'SELECT TABLE_NAME, TABLE_ROWS, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 2) AS size_mb
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC
             LIMIT 25'
        );
        $tables->execute([$wpConfig['database']]);
        $topTables = $tables->fetchAll();

        $totalSizeStmt = $pdo->prepare(
            'SELECT COUNT(*) AS table_count, ROUND(SUM(DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 2) AS total_mb
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?'
        );
        $totalSizeStmt->execute([$wpConfig['database']]);
        $totals = $totalSizeStmt->fetch();

        $p = $wpConfig['prefix'];
        $siteUrl = $pdo->query("SELECT option_value FROM `{$p}options` WHERE option_name = 'siteurl' LIMIT 1")->fetchColumn();
        $homeUrl = $pdo->query("SELECT option_value FROM `{$p}options` WHERE option_name = 'home' LIMIT 1")->fetchColumn();

        $freeGb = @disk_free_space($srcDir);
        $totalGb = @disk_total_space($srcDir);

        return [
            'src_db' => $wpConfig['database'],
            'src_host' => $wpConfig['host'],
            'src_port' => $wpConfig['port'],
            'prefix' => $wpConfig['prefix'],
            'siteurl' => $siteUrl,
            'home' => $homeUrl,
            'db_totals' => $totals,
            'top_tables' => $topTables,
            'disk_free_gb' => is_numeric($freeGb) ? round($freeGb / (1024 ** 3), 2) : null,
            'disk_total_gb' => is_numeric($totalGb) ? round($totalGb / (1024 ** 3), 2) : null,
            'dest_exists' => is_dir($destDir),
            'dest_wp_config_exists' => is_file($destDir . '/wp-config.php'),
        ];
    }

    protected function runFiles(string $srcDir, string $destDir, array $wpConfig): array
    {
        if (! is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }

        $destDb = (string) $this->option('dest-db');
        $destUser = (string) $this->option('dest-user');
        $destPass = (string) $this->option('dest-pass');
        $destHost = trim((string) $this->option('dest-host')) ?: $wpConfig['host'];

        if ($destPass === '' || $destDb === $wpConfig['database']) {
            throw new \RuntimeException('Missing --dest-pass or destination DB matches source DB.');
        }

        $started = microtime(true);
        $filesCopied = 0;
        $filesSkipped = 0;
        $dirsCreated = 0;

        $excludeTopDirs = ['beta', 'main', 'next', '.private'];
        $excludeTopFiles = ['default.php', 'wp-systems.php.json'];
        $skipRelPrefixes = [
            'wp-content/cache/',
            'wp-content/litespeed/',
            'wp-content/w3tc-config/',
            'wp-content/uploads/wp-rocket/',
            'wp-content/wpvividbackups/',
            'wp-content/updraft/',
            'wp-content/ai1wm-backups/',
            'wp-content/backups-dup-lite/',
            'wp-content/uploads/backup/',
            'wp-content/uploads/wc-logs/',
        ];

        // Remove any partial backup archives already copied inside beta ONLY (never source!)
        foreach ([$destDir . '/wp-content/wpvividbackups', $destDir . '/wp-content/uploads/backup'] as $purgeDir) {
            if (is_dir($purgeDir) && str_starts_with($purgeDir, $destDir . '/')) {
                $purgeIt = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($purgeDir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($purgeIt as $pItem) {
                    $pPath = $pItem->getPathname();
                    $pItem->isDir() ? @rmdir($pPath) : @unlink($pPath);
                }
                @rmdir($purgeDir);
            }
        }

        // Rewrite beta/wp-config.php immediately if already present so beta never points to live DB
        $writeBetaWpConfig = function () use ($destDir, $destDb, $destUser, $destPass, $destHost): void {
            $wpCfgPath = $destDir . '/wp-config.php';
            if (! is_file($wpCfgPath)) {
                return;
            }
            $cfgContent = @file_get_contents($wpCfgPath);
            if (! is_string($cfgContent) || $cfgContent === '') {
                return;
            }
            $cfgContent = preg_replace(
                "/define\(\s*(['\"])DB_NAME\\1\s*,\s*(['\"]).*?\\2\s*\)\s*;/",
                "define( 'DB_NAME', '" . addslashes($destDb) . "' );",
                $cfgContent
            ) ?? $cfgContent;
            $cfgContent = preg_replace(
                "/define\(\s*(['\"])DB_USER\\1\s*,\s*(['\"]).*?\\2\s*\)\s*;/",
                "define( 'DB_USER', '" . addslashes($destUser) . "' );",
                $cfgContent
            ) ?? $cfgContent;
            $cfgContent = preg_replace(
                "/define\(\s*(['\"])DB_PASSWORD\\1\s*,\s*(['\"]).*?\\2\s*\)\s*;/",
                "define( 'DB_PASSWORD', '" . addslashes($destPass) . "' );",
                $cfgContent
            ) ?? $cfgContent;
            $cfgContent = preg_replace(
                "/define\(\s*(['\"])DB_HOST\\1\s*,\s*(['\"]).*?\\2\s*\)\s*;/",
                "define( 'DB_HOST', '" . addslashes($destHost) . "' );",
                $cfgContent
            ) ?? $cfgContent;

            $destUrl = rtrim((string) $this->option('dest-url'), '/');
            if (! preg_match("/define\(\s*['\"]WP_HOME['\"]/", $cfgContent)) {
                $inject = "define( 'WP_HOME', '{$destUrl}' );\ndefine( 'WP_SITEURL', '{$destUrl}' );\n";
                $cfgContent = str_replace("/* That's all, stop editing!", $inject . "/* That's all, stop editing!", $cfgContent);
            }

            $cfgContent = preg_replace(
                "/define\(\s*(['\"])WP_CACHE\\1\s*,\s*true\s*\)\s*;/i",
                "define( 'WP_CACHE', false );",
                $cfgContent
            ) ?? $cfgContent;

            file_put_contents($wpCfgPath, $cfgContent);
        };
        $writeBetaWpConfig();

        $dirIterator = new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS);
        $filterIterator = new \RecursiveCallbackFilterIterator(
            $dirIterator,
            static function (\SplFileInfo $current, string $key, \Iterator $iterator) use ($srcDir, $excludeTopDirs, $excludeTopFiles, $skipRelPrefixes): bool {
                $abs = str_replace('\\', '/', $current->getPathname());
                $rel = ltrim(substr($abs, strlen($srcDir)), '/');
                if ($rel === '') {
                    return true;
                }
                $firstSeg = explode('/', $rel, 2)[0];
                if ($current->isDir() && in_array($firstSeg, $excludeTopDirs, true)) {
                    return false;
                }
                if ($current->isFile() && ! str_contains($rel, '/') && in_array($rel, $excludeTopFiles, true)) {
                    return false;
                }
                foreach ($skipRelPrefixes as $pref) {
                    if (str_starts_with($rel . '/', $pref)) {
                        return false;
                    }
                }
                return true;
            }
        );

        $it = new \RecursiveIteratorIterator($filterIterator, \RecursiveIteratorIterator::SELF_FIRST);
        $seen = 0;
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            $abs = str_replace('\\', '/', $item->getPathname());
            $rel = ltrim(substr($abs, strlen($srcDir)), '/');
            if ($rel === '') {
                continue;
            }
            $target = $destDir . '/' . $rel;

            if ($item->isDir()) {
                if (! is_dir($target)) {
                    @mkdir($target, 0755, true);
                    $dirsCreated++;
                }
            } elseif ($item->isFile()) {
                $dir = dirname($target);
                if (! is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                $srcSize = $item->getSize();
                // Always preserve customized beta/wp-config.php if it already points to beta DB
                if ($rel === 'wp-config.php' && is_file($target) && str_contains((string) @file_get_contents($target), $destDb)) {
                    $filesSkipped++;
                } elseif (! is_file($target) || @filesize($target) !== $srcSize) {
                    if (@copy($abs, $target)) {
                        $filesCopied++;
                        if ($rel === 'wp-config.php') {
                            $writeBetaWpConfig();
                        }
                    }
                } else {
                    $filesSkipped++;
                }
                $seen++;
                if ($seen % 500 === 0) {
                    @file_put_contents(storage_path('logs/wp-clone-beta-files-progress.json'), json_encode([
                        'files_copied' => $filesCopied,
                        'files_skipped' => $filesSkipped,
                        'last_rel' => $rel,
                        'updated_at' => now()->toIso8601String(),
                    ]));
                }
            }
        }

        // Ensure empty cache directory exists inside beta
        if (! is_dir($destDir . '/wp-content/cache')) {
            @mkdir($destDir . '/wp-content/cache', 0755, true);
        }

        // Write isolated DB credentials ONLY to beta/wp-config.php and remove default.php once core copy completes
        $writeBetaWpConfig();
        if (! is_file($destDir . '/wp-config.php')) {
            throw new \RuntimeException('beta/wp-config.php missing after copy');
        }
        if (is_file($destDir . '/default.php')) {
            @unlink($destDir . '/default.php');
        }

        if (is_file($destDir . '/wp-content/advanced-cache.php')) {
            @unlink($destDir . '/wp-content/advanced-cache.php');
        }

        return [
            'files_copied' => $filesCopied,
            'files_already_present' => $filesSkipped,
            'dirs_created' => $dirsCreated,
            'duration_sec' => round(microtime(true) - $started, 2),
            'beta_wp_config_updated' => true,
            'dest_db_host_set' => $destHost,
        ];
    }

    protected function runDbClone(array $wpConfig): array
    {
        $destDb = (string) $this->option('dest-db');
        $destUser = (string) $this->option('dest-user');
        $destPass = (string) $this->option('dest-pass');
        $destHost = trim((string) $this->option('dest-host')) ?: $wpConfig['host'];
        $resume = (bool) ((int) $this->option('resume-db'));

        if ($destPass === '' || $destDb === $wpConfig['database']) {
            throw new \RuntimeException('Missing --dest-pass or destination DB matches source DB.');
        }

        $started = microtime(true);
        $srcPdo = $this->connectSourceReadOnly($wpConfig);
        $srcStreamPdo = $this->connectSourceReadOnly($wpConfig);
        $srcStreamPdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $destPdo = $this->connectDest($destHost, $destDb, $destUser, $destPass);
        $destPdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $destPdo->exec('SET UNIQUE_CHECKS = 0');

        $existingDestTables = [];
        foreach ($destPdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM) as $dt) {
            $existingDestTables[$dt[0]] = true;
        }

        $tables = $srcPdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        $copiedTables = 0;
        $skippedResumedTables = 0;
        $copiedRows = 0;

        foreach ($tables as $tRow) {
            $table = $tRow[0];

            $createRow = $srcPdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
            if (empty($createRow[1])) {
                continue;
            }

            // Detect single-column numeric primary key for fast incremental resume
            $pkCol = null;
            $colsMeta = $srcPdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();
            $pks = [];
            foreach ($colsMeta as $cm) {
                if ($cm['Key'] === 'PRI') {
                    $pks[] = $cm;
                }
            }
            if (count($pks) === 1 && str_contains(strtolower((string) $pks[0]['Type']), 'int')) {
                $pkCol = (string) $pks[0]['Field'];
            }

            $whereAfter = '';
            if ($resume && isset($existingDestTables[$table])) {
                $srcCount = (int) $srcPdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
                $dstCount = (int) $destPdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
                if ($dstCount >= $srcCount && $srcCount > 0) {
                    $skippedResumedTables++;
                    continue;
                }
                if ($dstCount === 0 && $srcCount === 0) {
                    $skippedResumedTables++;
                    continue;
                }
                if ($pkCol !== null && $dstCount > 0) {
                    $maxPk = (int) $destPdo->query("SELECT COALESCE(MAX(`{$pkCol}`), 0) FROM `{$table}`")->fetchColumn();
                    if ($maxPk > 0) {
                        $whereAfter = " WHERE `{$pkCol}` > {$maxPk} ORDER BY `{$pkCol}` ASC";
                    } else {
                        $destPdo->exec("DROP TABLE IF EXISTS `{$table}`");
                        $destPdo->exec($createRow[1]);
                    }
                } else {
                    $destPdo->exec("DROP TABLE IF EXISTS `{$table}`");
                    $destPdo->exec($createRow[1]);
                }
            } else {
                $destPdo->exec("DROP TABLE IF EXISTS `{$table}`");
                $destPdo->exec($createRow[1]);
            }

            $selectSql = "SELECT * FROM `{$table}`" . ($whereAfter !== '' ? $whereAfter : ($pkCol ? " ORDER BY `{$pkCol}` ASC" : ''));
            $stmt = $srcStreamPdo->prepare($selectSql);
            $stmt->execute();

            $batch = [];
            $batchBytes = 0;
            $cols = null;
            $txOpen = false;
            $txRows = 0;

            $destPdo->beginTransaction();
            $txOpen = true;

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($cols === null) {
                    $cols = array_keys($row);
                }
                $vals = array_values($row);
                $rowBytes = 0;
                foreach ($vals as $v) {
                    if (is_string($v)) {
                        $rowBytes += strlen($v);
                    }
                }

                // Flush before exceeding ~800KB or 200 rows so packets stay well within MySQL limits
                if (! empty($batch) && ($batchBytes + $rowBytes > 800000 || count($batch) >= 200)) {
                    $this->insertBatch($destPdo, $table, $cols, $batch);
                    $copiedRows += count($batch);
                    $txRows += count($batch);
                    $batch = [];
                    $batchBytes = 0;

                    if ($txRows >= 2000) {
                        $destPdo->commit();
                        $destPdo->beginTransaction();
                        $txRows = 0;
                    }
                }

                $batch[] = $vals;
                $batchBytes += $rowBytes;
            }

            if (! empty($batch) && $cols !== null) {
                $this->insertBatch($destPdo, $table, $cols, $batch);
                $copiedRows += count($batch);
            }
            if ($txOpen && $destPdo->inTransaction()) {
                $destPdo->commit();
            }
            $copiedTables++;
        }

        $destPdo->exec('SET UNIQUE_CHECKS = 1');
        $destPdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        return [
            'tables_copied' => $copiedTables,
            'tables_resumed_skipped' => $skippedResumedTables,
            'rows_copied' => $copiedRows,
            'duration_sec' => round(microtime(true) - $started, 2),
        ];
    }

    protected function runRewrite(string $srcDir, string $destDir, array $wpConfig): array
    {
        $destDb = (string) $this->option('dest-db');
        $destUser = (string) $this->option('dest-user');
        $destPass = (string) $this->option('dest-pass');
        $destHost = trim((string) $this->option('dest-host')) ?: $wpConfig['host'];
        $destUrl = rtrim((string) $this->option('dest-url'), '/');

        if ($destPass === '' || $destDb === $wpConfig['database']) {
            throw new \RuntimeException('Missing --dest-pass or destination DB matches source DB.');
        }

        $destReadPdo = $this->connectDest($destHost, $destDb, $destUser, $destPass);
        $destReadPdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $destPdo = $this->connectDest($destHost, $destDb, $destUser, $destPass);
        $p = $wpConfig['prefix'];
        $started = microtime(true);

        $updOpt = $destPdo->prepare("UPDATE `{$p}options` SET option_value = ? WHERE option_name IN ('siteurl', 'home')");
        $updOpt->execute([$destUrl]);

        foreach ([$destDir . '/wp-content/uploads/elementor/css', $destDir . '/wp-content/cache'] as $dirToClean) {
            if (is_dir($dirToClean)) {
                foreach (glob($dirToClean . '/*') ?: [] as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
            }
        }

        $tables = $destPdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        $rowsUpdated = 0;

        foreach ($tables as $tRow) {
            $table = $tRow[0];
            $colInfos = $destPdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();
            $pkCols = [];
            $textCols = [];

            foreach ($colInfos as $c) {
                if ($c['Key'] === 'PRI') {
                    $pkCols[] = $c['Field'];
                }
                $type = strtolower((string) $c['Type']);
                if (str_contains($type, 'char') || str_contains($type, 'text') || str_contains($type, 'json')) {
                    $textCols[] = $c['Field'];
                }
            }

            if (empty($pkCols) || empty($textCols)) {
                continue;
            }

            $whereParts = array_map(static fn ($col) => "`{$col}` LIKE '%thuhashop.com%'", $textCols);
            $selectCols = array_merge($pkCols, $textCols);
            $sql = 'SELECT ' . implode(',', array_map(static fn ($c) => "`{$c}`", $selectCols))
                . " FROM `{$table}` WHERE " . implode(' OR ', $whereParts);

            $stmt = $destReadPdo->prepare($sql);
            $stmt->execute();

            $destPdo->beginTransaction();
            $txUpdates = 0;

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $updates = [];
                $params = [];
                foreach ($textCols as $col) {
                    $orig = $row[$col];
                    if (! is_string($orig) || stripos($orig, 'thuhashop.com') === false) {
                        continue;
                    }
                    $newVal = $this->replaceDomainRecursive($orig, $destUrl);
                    if ($newVal !== $orig) {
                        $updates[] = "`{$col}` = ?";
                        $params[] = $newVal;
                    }
                }
                if (! empty($updates)) {
                    $pkWhere = [];
                    foreach ($pkCols as $pk) {
                        $pkWhere[] = "`{$pk}` = ?";
                        $params[] = $row[$pk];
                    }
                    $uSql = "UPDATE `{$table}` SET " . implode(', ', $updates) . ' WHERE ' . implode(' AND ', $pkWhere);
                    $destPdo->prepare($uSql)->execute($params);
                    $rowsUpdated++;
                    $txUpdates++;
                    if ($txUpdates >= 250) {
                        $destPdo->commit();
                        $destPdo->beginTransaction();
                        $txUpdates = 0;
                    }
                }
            }

            if ($destPdo->inTransaction()) {
                $destPdo->commit();
            }
        }

        $destPdo->exec("DELETE FROM `{$p}options` WHERE option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'");

        return [
            'dest_url' => $destUrl,
            'rows_rewritten' => $rowsUpdated,
            'duration_sec' => round(microtime(true) - $started, 2),
        ];
    }

    protected function replaceDomainRecursive(mixed $data, string $destUrl): mixed
    {
        if (is_string($data)) {
            $trimmed = trim($data);
            if ($trimmed !== '' && preg_match('/^(a|s|i|d|b|N):/', $trimmed) && ! preg_match('/(^|;)O:\d+:/', $trimmed)) {
                $unserialized = @unserialize($data, ['allowed_classes' => false]);
                if ($unserialized !== false || $trimmed === 'b:0;') {
                    $updated = $this->replaceDomainRecursive($unserialized, $destUrl);
                    return serialize($updated);
                }
            }
            if ($trimmed !== '' && preg_match('/(^|;)O:\d+:/', $trimmed)) {
                return preg_replace_callback(
                    '/s:(\d+):"(.*?)";/s',
                    function (array $m) use ($destUrl): string {
                        if ((int) $m[1] === strlen($m[2])) {
                            $replaced = $this->replaceUrlInString($m[2], $destUrl);
                            return 's:' . strlen($replaced) . ':"' . $replaced . '";';
                        }
                        return $m[0];
                    },
                    $data
                ) ?? $data;
            }
            return $this->replaceUrlInString($data, $destUrl);
        }

        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                $newKey = is_string($k) ? $this->replaceUrlInString($k, $destUrl) : $k;
                $out[$newKey] = $this->replaceDomainRecursive($v, $destUrl);
            }
            return $out;
        }

        return $data;
    }

    protected function replaceUrlInString(string $str, string $destUrl): string
    {
        if (stripos($str, 'thuhashop.com') === false) {
            return $str;
        }

        $destHost = parse_url($destUrl, PHP_URL_HOST) ?: 'beta.thuhashop.com';
        $destEscaped = str_replace('/', '\\/', $destUrl);

        $str = preg_replace(
            '#https?:\\\\/\\\\/(?:www\.)?thuhashop\.com#i',
            $destEscaped,
            $str
        ) ?? $str;

        $str = preg_replace(
            '#(?<![A-Za-z0-9@._-])(?:https?://(?:www\.)?|//)thuhashop\.com#i',
            $destUrl,
            $str
        ) ?? $str;

        $str = preg_replace(
            '#(?<![A-Za-z0-9@._-])www\.thuhashop\.com#i',
            $destHost,
            $str
        ) ?? $str;

        return $str;
    }

    protected function insertBatch(PDO $pdo, string $table, array $cols, array $rows): void
    {
        $colSql = implode(',', array_map(static fn ($c) => "`{$c}`", $cols));
        $rowPlaceholder = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $allPlaceholders = implode(',', array_fill(0, count($rows), $rowPlaceholder));
        $flat = [];
        foreach ($rows as $r) {
            foreach ($r as $v) {
                $flat[] = $v;
            }
        }
        $pdo->prepare("INSERT INTO `{$table}` ({$colSql}) VALUES {$allPlaceholders}")->execute($flat);
    }

    protected function connectSourceReadOnly(array $wpConfig): PDO
    {
        $dsn = "mysql:host={$wpConfig['host']};port={$wpConfig['port']};dbname={$wpConfig['database']};charset=utf8mb4";
        $pdo = new PDO($dsn, $wpConfig['username'], $wpConfig['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');

        return $pdo;
    }

    protected function connectDest(string $host, string $db, string $user, string $pass): PDO
    {
        $dsn = "mysql:host={$host};port=3306;dbname={$db};charset=utf8mb4";
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    protected function parseWpConfig(string $path): ?array
    {
        $content = @file_get_contents($path);
        if (! is_string($content)) {
            return null;
        }
        $getConst = static function (string $name) use ($content): ?string {
            if (preg_match("/define\(\s*['\"]" . preg_quote($name, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $content, $m)) {
                return $m[1];
            }
            return null;
        };

        $db = $getConst('DB_NAME');
        $user = $getConst('DB_USER');
        $pass = $getConst('DB_PASSWORD');
        $rawHost = $getConst('DB_HOST') ?? 'localhost';
        $prefix = 'wp_';
        if (preg_match("/\\\$table_prefix\s*=\s*['\"]([^'\"]+)['\"]/", $content, $pm)) {
            $prefix = $pm[1];
        }

        if (! $db || ! $user) {
            return null;
        }

        $host = $rawHost;
        $port = '3306';
        if (str_contains($rawHost, ':')) {
            [$host, $port] = explode(':', $rawHost, 2);
        }

        return [
            'database' => $db,
            'username' => $user,
            'password' => $pass ?? '',
            'host' => $host,
            'port' => $port,
            'prefix' => $prefix,
        ];
    }
}
