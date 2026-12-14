<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

class DatabaseDumpService
{
    /**
     * Dump the entire active database to a SQL file using pure PHP PDO (no mysqldump binary required).
     * Supports MySQL, MariaDB, and SQLite reliably with chunked streaming to keep RAM low.
     *
     * @return array{path: string, tables_count: int, size_bytes: int, sha256: string, driver: string}
     */
    public function dumpToFile(string $outputPath, ?string $connectionName = null): array
    {
        $connection = DB::connection($connectionName);
        $driver = $connection->getDriverName();
        $pdo = $connection->getPdo();

        $dir = dirname($outputPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create temp directory for database dump: {$dir}");
        }

        $handle = @fopen($outputPath, 'wb');
        if (! $handle) {
            throw new RuntimeException("Unable to open database dump output file: {$outputPath}");
        }

        $tablesCount = 0;

        try {
            $appName = config('app.name', 'Monologue Edu');
            $appUrl = config('app.url', '');
            $timestamp = now()->toIso8601String();

            fwrite($handle, "-- ============================================================\n");
            fwrite($handle, "-- {$appName} Full Database Backup\n");
            fwrite($handle, "-- Source URL : {$appUrl}\n");
            fwrite($handle, "-- Driver     : {$driver}\n");
            fwrite($handle, "-- Generated  : {$timestamp}\n");
            fwrite($handle, "-- ============================================================\n\n");

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $tablesCount = $this->dumpMySql($pdo, $handle);
            } elseif ($driver === 'sqlite') {
                $tablesCount = $this->dumpSqlite($pdo, $handle);
            } else {
                throw new RuntimeException("Unsupported database driver for backup: {$driver}");
            }
        } finally {
            fclose($handle);
        }

        return [
            'path' => $outputPath,
            'tables_count' => $tablesCount,
            'size_bytes' => (int) (@filesize($outputPath) ?: 0),
            'sha256' => hash_file('sha256', $outputPath) ?: '',
            'driver' => $driver,
        ];
    }

    protected function dumpMySql(PDO $pdo, $handle): int
    {
        fwrite($handle, "SET NAMES utf8mb4;\n");
        fwrite($handle, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n");
        fwrite($handle, "SET time_zone = '+06:00';\n");
        fwrite($handle, "SET FOREIGN_KEY_CHECKS = 0;\n\n");

        $tables = [];
        $views = [];

        $stmt = $pdo->query('SHOW FULL TABLES');
        if ($stmt) {
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                $name = (string) $row[0];
                $type = strtoupper((string) ($row[1] ?? 'BASE TABLE'));
                if ($type === 'VIEW') {
                    $views[] = $name;
                } else {
                    $tables[] = $name;
                }
            }
        }

        foreach ($tables as $table) {
            $escapedTable = str_replace('`', '``', $table);
            fwrite($handle, "-- ------------------------------------------------------------\n");
            fwrite($handle, "-- Table structure for `{$escapedTable}`\n");
            fwrite($handle, "-- ------------------------------------------------------------\n");
            fwrite($handle, "DROP TABLE IF EXISTS `{$escapedTable}`;\n");

            $createStmt = $pdo->query("SHOW CREATE TABLE `{$escapedTable}`");
            $createRow = $createStmt ? $createStmt->fetch(PDO::FETCH_NUM) : null;
            if (! empty($createRow[1])) {
                fwrite($handle, $createRow[1] . ";\n\n");
            }

            // Stream rows in batches of 50 per INSERT statement
            $dataStmt = $pdo->query("SELECT * FROM `{$escapedTable}`");
            if ($dataStmt) {
                $batch = [];
                $columnList = null;

                while ($row = $dataStmt->fetch(PDO::FETCH_ASSOC)) {
                    if ($columnList === null) {
                        $cols = array_map(fn ($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row));
                        $columnList = implode(', ', $cols);
                    }

                    $values = [];
                    foreach ($row as $val) {
                        $values[] = $this->formatSqlValue($pdo, $val);
                    }
                    $batch[] = '(' . implode(', ', $values) . ')';

                    if (count($batch) >= 50) {
                        fwrite($handle, "INSERT INTO `{$escapedTable}` ({$columnList}) VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }

                if (! empty($batch)) {
                    fwrite($handle, "INSERT INTO `{$escapedTable}` ({$columnList}) VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                fwrite($handle, "\n");
            }
        }

        foreach ($views as $view) {
            $escapedView = str_replace('`', '``', $view);
            fwrite($handle, "-- View structure for `{$escapedView}`\n");
            fwrite($handle, "DROP VIEW IF EXISTS `{$escapedView}`;\n");
            $createStmt = $pdo->query("SHOW CREATE VIEW `{$escapedView}`");
            $createRow = $createStmt ? $createStmt->fetch(PDO::FETCH_NUM) : null;
            if (! empty($createRow[1])) {
                fwrite($handle, $createRow[1] . ";\n\n");
            }
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS = 1;\n");

        return count($tables);
    }

    protected function dumpSqlite(PDO $pdo, $handle): int
    {
        fwrite($handle, "PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n\n");

        $tables = [];
        $stmt = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        if ($stmt) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $tables[] = $row;
            }
        }

        foreach ($tables as $t) {
            $name = (string) $t['name'];
            $escapedTable = str_replace('"', '""', $name);
            fwrite($handle, "-- Table structure for \"{$escapedTable}\"\n");
            fwrite($handle, "DROP TABLE IF EXISTS \"{$escapedTable}\";\n");
            if (! empty($t['sql'])) {
                fwrite($handle, $t['sql'] . ";\n\n");
            }

            $dataStmt = $pdo->query("SELECT * FROM \"{$escapedTable}\"");
            if ($dataStmt) {
                while ($row = $dataStmt->fetch(PDO::FETCH_ASSOC)) {
                    $cols = array_map(fn ($c) => '"' . str_replace('"', '""', (string) $c) . '"', array_keys($row));
                    $vals = [];
                    foreach ($row as $val) {
                        $vals[] = $this->formatSqlValue($pdo, $val);
                    }
                    fwrite($handle, 'INSERT INTO "' . $escapedTable . '" (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ");\n");
                }
                fwrite($handle, "\n");
            }
        }

        fwrite($handle, "COMMIT;\nPRAGMA foreign_keys=ON;\n");

        return count($tables);
    }

    protected function formatSqlValue(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $quoted = $pdo->quote((string) $value);
        if ($quoted === false) {
            return "'" . str_replace(["\\", "'", "\0", "\n", "\r"], ["\\\\", "\\'", "\\0", "\\n", "\\r"], (string) $value) . "'";
        }

        return $quoted;
    }
}
