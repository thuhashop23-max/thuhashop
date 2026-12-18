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
        {--dest-host=127.0.0.1 : Destination DB host}
        {--dest-db=u825551938_beta_wp : Destination DB name}
        {--dest-user=u825551938_beta_wp : Destination DB user}
        {--dest-pass= : Destination DB password}
        {--dest-url=https://beta.thuhashop.com : Target site URL}';

    protected $description = 'Safely clone live thuhashop.com WordPress site to beta.thuhashop.com (strictly read-only on source)';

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

        $bins = [];
        foreach (['rsync', 'mysqldump', 'mysql', 'wp', 'cp'] as $bin) {
            $out = [];
            $code = 1;
            @exec('which ' . escapeshellarg($bin) . ' 2>/dev/null', $out, $code);
            $bins[$bin] = $code === 0 && ! empty($out[0]) ? trim($out[0]) : null;
        }

        $diskOut = [];
        @exec('df -h ' . escapeshellarg($srcDir) . ' 2>/dev/null', $diskOut);

        $wpContentOut = [];
        @exec('du -sh ' . escapeshellarg($srcDir . '/wp-content') . ' 2>/dev/null', $wpContentOut);

        return [
            'src_db' => $wpConfig['database'],
            'src_host' => $wpConfig['host'],
            'prefix' => $wpConfig['prefix'],
            'siteurl' => $siteUrl,
            'home' => $homeUrl,
            'db_totals' => $totals,
            'top_tables' => $topTables,
            'binaries' => $bins,
            'disk' => $diskOut,
            'wp_content_size' => $wpContentOut[0] ?? null,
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
        $destHost = (string) $this->option('dest-host');
        if ($destPass === '' || $destDb === $wpConfig['database']) {
            throw new \RuntimeException('Missing --dest-pass or destination DB matches source DB.');
        }

        $started = microtime(true);
        $rsyncBin = trim((string) @shell_exec('which rsync 2>/dev/null'));
        $copiedVia = 'php';
        $filesCopied = 0;

        // Top-level directories/files in public_html belonging to OTHER apps MUST be excluded
        $topExcludes = ['beta', 'main', 'next', 'default.php', 'wp-systems.php.json', '.private'];

        if ($rsyncBin !== '') {
            $copiedVia = 'rsync';
            $excludes = [
                '--exclude=/beta',
                '--exclude=/beta/*',
                '--exclude=/main',
                '--exclude=/main/*',
                '--exclude=/next',
                '--exclude=/next/*',
                '--exclude=/default.php',
                '--exclude=/wp-systems.php.json',
                '--exclude=/.private',
                '--exclude=wp-content/cache/*',
                '--exclude=wp-content/litespeed/*',
                '--exclude=wp-content/w3tc-config/*',
                '--exclude=wp-content/uploads/wp-rocket/*',
            ];
            $cmd = escapeshellarg($rsyncBin) . ' -a ' . implode(' ', $excludes) . ' '
                . escapeshellarg($srcDir . '/') . ' ' . escapeshellarg($destDir . '/') . ' 2>&1';
            $out = [];
            $code = 1;
            @exec($cmd, $out, $code);
            if ($code !== 0) {
                throw new \RuntimeException('rsync failed (' . $code . '): ' . implode("\n", array_slice($out, 0, 20)));
            }
        } else {
            $skipRelPrefixes = [
                'beta/', 'main/', 'next/', 'default.php', 'wp-systems.php.json', '.private/',
                'wp-content/cache/', 'wp-content/litespeed/', 'wp-content/uploads/wp-rocket/',
            ];
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $item) {
                $abs = $item->getPathname();
                $rel = ltrim(substr($abs, strlen($srcDir)), '/');
                if (in_array($rel, $topExcludes, true)) {
                    continue;
                }
                $skip = false;
                foreach ($skipRelPrefixes as $pref) {
                    if (str_starts_with($rel . '/', $pref) || str_starts_with($rel, $pref)) {
                        $skip = true;
                        break;
                    }
                }
                if ($skip) {
                    continue;
                }
                $target = $destDir . '/' . $rel;
                if ($item->isDir()) {
                    if (! is_dir($target)) {
                        @mkdir($target, 0755, true);
                    }
                } elseif ($item->isFile()) {
                    $dir = dirname($target);
                    if (! is_dir($dir)) {
                        @mkdir($dir, 0755, true);
                    }
                    if (! is_file($target) || filesize($target) !== $item->getSize()) {
                        @copy($abs, $target);
                        $filesCopied++;
                    }
                }
            }
        }

        // Remove Coming Soon default.php inside beta if present
        if (is_file($destDir . '/default.php')) {
            @unlink($destDir . '/default.php');
        }

        // Ensure wp-content/cache exists empty inside beta
        if (! is_dir($destDir . '/wp-content/cache')) {
            @mkdir($destDir . '/wp-content/cache', 0755, true);
        }

        // Write isolated DB credentials ONLY to beta/wp-config.php (never source!)
        $wpCfgPath = $destDir . '/wp-config.php';
        $cfgContent = @file_get_contents($wpCfgPath);
        if (! is_string($cfgContent) || $cfgContent === '') {
            throw new \RuntimeException('beta/wp-config.php missing after copy');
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

        // Force beta WP_HOME & WP_SITEURL + prevent accidental WP Rocket writing wrong cache domain
        $destUrl = rtrim((string) $this->option('dest-url'), '/');
        if (! preg_match("/define\(\s*['\"]WP_HOME['\"]/", $cfgContent)) {
            $inject = "define( 'WP_HOME', '{$destUrl}' );\ndefine( 'WP_SITEURL', '{$destUrl}' );\n";
            $cfgContent = str_replace("/* That's all, stop editing!", $inject . "/* That's all, stop editing!", $cfgContent);
        }

        // Disable WP_CACHE in beta initially so fresh uncached pages render right away
        $cfgContent = preg_replace(
            "/define\(\s*(['\"])WP_CACHE\\1\s*,\s*true\s*\)\s*;/i",
            "define( 'WP_CACHE', false );",
            $cfgContent
        ) ?? $cfgContent;

        file_put_contents($wpCfgPath, $cfgContent);

        // Remove beta advanced-cache.php if present so WP Rocket/cache never serves thuhashop.com cached pages
        if (is_file($destDir . '/wp-content/advanced-cache.php')) {
            @unlink($destDir . '/wp-content/advanced-cache.php');
        }

        return [
            'copied_via' => $copiedVia,
            'files_copied_php' => $filesCopied,
            'duration_sec' => round(microtime(true) - $started, 2),
            'beta_wp_config_updated' => true,
        ];
    }

    protected function runDbClone(array $wpConfig): array
    {
        $destDb = (string) $this->option('dest-db');
        $destUser = (string) $this->option('dest-user');
        $destPass = (string) $this->option('dest-pass');
        $destHost = (string) $this->option('dest-host');

        if ($destPass === '' || $destDb === $wpConfig['database']) {
            throw new \RuntimeException('Missing --dest-pass or destination DB matches source DB.');
        }

        $started = microtime(true);
        $mysqldumpBin = trim((string) @shell_exec('which mysqldump 2>/dev/null'));
        $mysqlBin = trim((string) @shell_exec('which mysql 2>/dev/null'));

        if ($mysqldumpBin !== '' && $mysqlBin !== '') {
            // Stream mysqldump --single-transaction --quick directly into target beta DB (zero disk dump needed, read-only snapshot on InnoDB)
            $srcPort = $wpConfig['port'] ?: '3306';
            $srcHost = $wpConfig['host'];

            $dumpCmd = escapeshellarg($mysqldumpBin)
                . ' --host=' . escapeshellarg($srcHost)
                . ' --port=' . escapeshellarg($srcPort)
                . ' --user=' . escapeshellarg($wpConfig['username'])
                . ' --password=' . escapeshellarg($wpConfig['password'])
                . ' --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 '
                . escapeshellarg($wpConfig['database']);

            $importCmd = escapeshellarg($mysqlBin)
                . ' --host=' . escapeshellarg($destHost)
                . ' --port=3306'
                . ' --user=' . escapeshellarg($destUser)
                . ' --password=' . escapeshellarg($destPass)
                . ' --default-character-set=utf8mb4 '
                . escapeshellarg($destDb);

            $out = [];
            $code = 1;
            @exec('bash -lc ' . escapeshellarg("set -o pipefail; ({$dumpCmd}) 2>/tmp/wp_dump_err.log | ({$importCmd}) 2>/tmp/wp_imp_err.log"), $out, $code);
            if ($code === 0) {
                $destPdo = $this->connectDest($destHost, $destDb, $destUser, $destPass);
                $count = (int) $destPdo->query(
                    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $destPdo->quote($destDb)
                )->fetchColumn();

                return [
                    'method' => 'mysqldump_pipe',
                    'tables_in_beta_db' => $count,
                    'duration_sec' => round(microtime(true) - $started, 2),
                ];
            }

            $dumpErr = @file_get_contents('/tmp/wp_dump_err.log') ?: '';
            $impErr = @file_get_contents('/tmp/wp_imp_err.log') ?: '';
            @unlink('/tmp/wp_dump_err.log');
            @unlink('/tmp/wp_imp_err.log');
            throw new \RuntimeException("DB pipe clone failed ({$code}): dump={$dumpErr} | import={$impErr}");
        }

        // Fallback pure PDO clone if CLI binaries are unavailable
        $srcPdo = $this->connectSourceReadOnly($wpConfig);
        $destPdo = $this->connectDest($destHost, $destDb, $destUser, $destPass);
        $destPdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        $tables = $srcPdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        $copiedTables = 0;
        $copiedRows = 0;

        foreach ($tables as $tRow) {
            $table = $tRow[0];
            $createRow = $srcPdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
            if (empty($createRow[1])) {
                continue;
            }
            $destPdo->exec("DROP TABLE IF EXISTS `{$table}`");
            $destPdo->exec($createRow[1]);

            $stmt = $srcPdo->prepare("SELECT * FROM `{$table}`");
            $stmt->execute();

            $batch = [];
            $cols = null;
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($cols === null) {
                    $cols = array_keys($row);
                }
                $batch[] = array_values($row);
                if (count($batch) >= 250) {
                    $this->insertBatch($destPdo, $table, $cols, $batch);
                    $copiedRows += count($batch);
                    $batch = [];
                }
            }
            if (! empty($batch) && $cols !== null) {
                $this->insertBatch($destPdo, $table, $cols, $batch);
                $copiedRows += count($batch);
            }
            $copiedTables++;
        }

        $destPdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        return [
            'method' => 'pdo_chunked',
            'tables_copied' => $copiedTables,
            'rows_copied' => $copiedRows,
            'duration_sec' => round(microtime(true) - $started, 2),
        ];
    }

    protected function runRewrite(string $srcDir, string $destDir, array $wpConfig): array
    {
        $destDb = (string) $this->option('dest-db');
        $destUser = (string) $this->option('dest-user');
        $destPass = (string) $this->option('dest-pass');
        $destHost = (string) $this->option('dest-host');
        $destUrl = rtrim((string) $this->option('dest-url'), '/');

        if ($destPass === '' || $destDb === $wpConfig['database']) {
            throw new \RuntimeException('Missing --dest-pass or destination DB matches source DB.');
        }

        $destPdo = $this->connectDest($destHost, $destDb, $destUser, $destPass);
        $p = $wpConfig['prefix'];
        $started = microtime(true);

        // 1. Update core siteurl & home on beta DB ONLY
        $updOpt = $destPdo->prepare("UPDATE `{$p}options` SET option_value = ? WHERE option_name IN ('siteurl', 'home')");
        $updOpt->execute([$destUrl]);

        // 2. Clean beta Elementor CSS & disable conflicting cache/security URLs on beta
        foreach ([$destDir . '/wp-content/uploads/elementor/css', $destDir . '/wp-content/cache'] as $dirToClean) {
            if (is_dir($dirToClean)) {
                foreach (glob($dirToClean . '/*') ?: [] as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
            }
        }

        // 3. Rewrite URLs safely across all tables in beta DB (serialized-safe & JSON-escaped-safe!)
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

            $rows = $destPdo->query($sql)->fetchAll();
            foreach ($rows as $row) {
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
                }
            }
        }

        // Flush WP rewrite/cache transients inside beta DB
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

        // Escaped JSON slashes: https:\/\/(www.)?thuhashop.com
        $str = preg_replace(
            '#https?:\\\\/\\\\/(?:www\.)?thuhashop\.com#i',
            $destEscaped,
            $str
        ) ?? $str;

        // Normal URLs: https://(www.)?thuhashop.com or //thuhashop.com (never matching main., next., beta., or emails)
        $str = preg_replace(
            '#(?<![A-Za-z0-9@._-])(?:https?://(?:www\.)?|//)thuhashop\.com#i',
            $destUrl,
            $str
        ) ?? $str;

        // www.thuhashop.com without scheme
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
        // STRICTLY READ-ONLY ON LIVE SOURCE DB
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
