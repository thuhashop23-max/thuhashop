<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

class MigrateWordPressUsers extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'migrate:wordpress-users
                            {--wp-config= : Path to WordPress wp-config.php (read-only)}
                            {--file= : Path to exported JSON file with WordPress users}
                            {--host= : WordPress MySQL Host (e.g. 127.0.0.1)}
                            {--port=3306 : WordPress MySQL Port}
                            {--database= : WordPress Database name}
                            {--username= : WordPress Database username}
                            {--password= : WordPress Database password}
                            {--prefix=wp_ : WordPress table prefix (default: wp_)}
                            {--chunk=500 : Number of users to read per batch (throttled for live sites)}
                            {--sleep-ms=50 : Milliseconds to pause between batches to protect live site}
                            {--inspect : Read-only inspection of source user count and phone meta keys without importing}';

    /**
     * The console command description.
     */
    protected $description = 'Safely migrate all users (read-only, chunked, zero-lock) from WordPress into Laravel';

    /** @var array<int, string> */
    private array $phoneMetaKeys = [
        'digits_phone',
        'digits_phone_no',
        'digt_countrycode',
        'billing_phone',
        'phone',
        'phone_number',
        'mobile',
        'mobile_number',
        'user_phone',
        '_tutor_profile_phone_number',
        'first_name',
        'last_name',
    ];

    public function handle(): int
    {
        $filePath = $this->option('file');
        if ($filePath) {
            return $this->migrateFromFile($filePath);
        }

        $conn = $this->resolveConnectionConfig();
        if (! $conn) {
            $this->warn('No migration source provided! Use --wp-config=... or --database=... or --file=...');
            return Command::INVALID;
        }

        return $this->migrateFromDatabase($conn);
    }

    /**
     * @return array{host:string,port:int,database:string,username:string,password:string,prefix:string}|null
     */
    protected function resolveConnectionConfig(): ?array
    {
        $wpConfigPath = $this->option('wp-config');
        if ($wpConfigPath) {
            if (! is_file($wpConfigPath) || ! is_readable($wpConfigPath)) {
                $this->error("Cannot read wp-config.php at: {$wpConfigPath}");
                return null;
            }

            $content = file_get_contents($wpConfigPath);
            if ($content === false) {
                $this->error("Failed reading wp-config.php");
                return null;
            }

            $extractDefine = static function (string $name, string $src): ?string {
                if (preg_match("/define\s*\(\s*['\"]" . preg_quote($name, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                    return $m[1];
                }
                return null;
            };

            $dbName = $extractDefine('DB_NAME', $content);
            $dbUser = $extractDefine('DB_USER', $content);
            $dbPass = $extractDefine('DB_PASSWORD', $content);
            $dbHostRaw = $extractDefine('DB_HOST', $content) ?: '127.0.0.1';
            $prefix = 'wp_';
            if (preg_match('/\$table_prefix\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $content, $pm)) {
                $prefix = $pm[1];
            }

            $host = '127.0.0.1';
            $port = 3306;
            if (str_contains($dbHostRaw, ':')) {
                [$h, $p] = explode(':', $dbHostRaw, 2);
                $host = ($h === 'localhost' || $h === '') ? '127.0.0.1' : $h;
                if (ctype_digit($p)) {
                    $port = (int) $p;
                }
            } else {
                $host = ($dbHostRaw === 'localhost' || $dbHostRaw === '') ? '127.0.0.1' : $dbHostRaw;
            }

            if (! $dbName || ! $dbUser) {
                $this->error('Could not parse DB_NAME or DB_USER from wp-config.php');
                return null;
            }

            return [
                'host' => $host,
                'port' => $port,
                'database' => $dbName,
                'username' => $dbUser,
                'password' => $dbPass ?? '',
                'prefix' => $prefix,
            ];
        }

        $dbName = $this->option('database');
        if (! $dbName) {
            return null;
        }

        return [
            'host' => $this->option('host') ?: '127.0.0.1',
            'port' => (int) ($this->option('port') ?: 3306),
            'database' => (string) $dbName,
            'username' => (string) $this->option('username'),
            'password' => (string) ($this->option('password') ?: ''),
            'prefix' => (string) ($this->option('prefix') ?: 'wp_'),
        ];
    }

    /**
     * @param array{host:string,port:int,database:string,username:string,password:string,prefix:string} $conn
     */
    protected function migrateFromDatabase(array $conn): int
    {
        $prefix = $conn['prefix'];
        if (! preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
            $this->error('Invalid WordPress table prefix.');
            return Command::FAILURE;
        }

        $usersTable = "`{$prefix}users`";
        $metaTable = "`{$prefix}usermeta`";

        $this->info("Connecting read-only to WordPress database [{$conn['database']}] (prefix: {$prefix})...");

        try {
            $dsn = "mysql:host={$conn['host']};port={$conn['port']};dbname={$conn['database']};charset=utf8mb4";
            $pdo = new PDO($dsn, $conn['username'], $conn['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            // Zero-lock, strictly read-only session on source WordPress database
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        } catch (\Throwable $e) {
            $this->error('Database connection failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $totalWpUsers = (int) $pdo->query("SELECT COUNT(*) FROM {$usersTable}")->fetchColumn();
        $this->info("Total WordPress users found: {$totalWpUsers}");

        if ($this->option('inspect')) {
            $sampleIds = $pdo->query("SELECT ID FROM {$usersTable} ORDER BY ID DESC LIMIT 100")->fetchAll(PDO::FETCH_COLUMN);
            if (! empty($sampleIds)) {
                $in = implode(',', array_map('intval', $sampleIds));
                $keyRows = $pdo->query(
                    "SELECT meta_key, COUNT(*) AS cnt FROM {$metaTable} WHERE user_id IN ({$in}) AND (meta_key LIKE '%phone%' OR meta_key LIKE '%digit%' OR meta_key LIKE '%mobile%') GROUP BY meta_key ORDER BY cnt DESC"
                )->fetchAll();
                $this->info('Phone-related meta keys in latest 100 WP users:');
                foreach ($keyRows as $kr) {
                    $this->line(" - {$kr['meta_key']}: {$kr['cnt']}");
                }
            }
            $currentLaravelUsers = DB::table('users')->count();
            $this->info("Current Laravel users count: {$currentLaravelUsers}");
            return Command::SUCCESS;
        }

        $chunkSize = max(50, min(2000, (int) $this->option('chunk')));
        $sleepUs = max(0, (int) $this->option('sleep-ms')) * 1000;

        // Preload existing phones and emails from Laravel in O(1) lookup sets
        $existingPhones = [];
        $existingEmails = [];
        foreach (DB::table('users')->select('phone', 'email')->cursor() as $u) {
            if (! empty($u->phone)) {
                $existingPhones[$u->phone] = true;
            }
            if (! empty($u->email)) {
                $existingEmails[strtolower(trim($u->email))] = true;
            }
        }

        $year = date('Y');
        $regPrefix = "EG-{$year}-";
        $latestReg = DB::table('users')
            ->where('registration_number', 'like', "{$regPrefix}%")
            ->orderBy('id', 'desc')
            ->value('registration_number');
        $nextSeq = 1;
        if ($latestReg && preg_match('/' . preg_quote($regPrefix, '/') . '(\d+)/', $latestReg, $m)) {
            $nextSeq = (int) $m[1] + 1;
        } else {
            $nextSeq = max(1, DB::table('users')->count() + 1);
        }

        $existingRegNos = [];
        foreach (DB::table('users')->whereNotNull('registration_number')->pluck('registration_number') as $rn) {
            $existingRegNos[$rn] = true;
        }

        $importedWithPhone = 0;
        $importedEmailOnly = 0;
        $skipped = 0;
        $invalid = 0;
        $lastId = 0;
        $processed = 0;

        $metaKeyPlaceholders = implode(',', array_fill(0, count($this->phoneMetaKeys), '?'));

        $userStmt = $pdo->prepare(
            "SELECT ID, user_login, user_email, user_pass, display_name, user_registered
             FROM {$usersTable}
             WHERE ID > ?
             ORDER BY ID ASC
             LIMIT {$chunkSize}"
        );

        while (true) {
            $userStmt->execute([$lastId]);
            $batch = $userStmt->fetchAll();

            if (empty($batch)) {
                break;
            }

            $ids = array_map(static fn ($r) => (int) $r['ID'], $batch);
            $lastId = end($ids);

            // Fetch only the needed meta keys for this small batch (indexed on user_id)
            $idPlaceholders = implode(',', array_fill(0, count($ids), '?'));
            $metaStmt = $pdo->prepare(
                "SELECT user_id, meta_key, meta_value
                 FROM {$metaTable}
                 WHERE user_id IN ({$idPlaceholders})
                   AND meta_key IN ({$metaKeyPlaceholders})"
            );
            $metaStmt->execute(array_merge($ids, $this->phoneMetaKeys));

            $metaByUser = [];
            while ($mRow = $metaStmt->fetch()) {
                $uid = (int) $mRow['user_id'];
                $k = $mRow['meta_key'];
                if (! isset($metaByUser[$uid][$k]) && $mRow['meta_value'] !== null && $mRow['meta_value'] !== '') {
                    $metaByUser[$uid][$k] = trim((string) $mRow['meta_value']);
                }
            }

            $now = now()->toDateTimeString();
            $toInsert = [];

            foreach ($batch as $row) {
                $processed++;
                $uid = (int) $row['ID'];
                $meta = $metaByUser[$uid] ?? [];

                $normalizedPhone = $this->extractNormalizedPhone($row, $meta);
                $rawEmail = ! empty($row['user_email']) ? strtolower(trim((string) $row['user_email'])) : null;
                if ($rawEmail && ! filter_var($rawEmail, FILTER_VALIDATE_EMAIL)) {
                    $rawEmail = null;
                }

                // Skip if phone already exists in Laravel
                if ($normalizedPhone && isset($existingPhones[$normalizedPhone])) {
                    $skipped++;
                    continue;
                }

                // If email-only user (no valid phone), skip if email already exists
                if (! $normalizedPhone) {
                    if (! $rawEmail) {
                        $invalid++;
                        continue;
                    }
                    if (isset($existingEmails[$rawEmail])) {
                        $skipped++;
                        continue;
                    }
                }

                // Ensure email is unique (users.email is NOT NULL UNIQUE)
                $finalEmail = $rawEmail;
                if (! $finalEmail || isset($existingEmails[$finalEmail])) {
                    $baseSlug = $normalizedPhone ? ltrim($normalizedPhone, '+') : "wpuser_{$uid}";
                    $finalEmail = "{$baseSlug}@migrated.thuhashop.com";
                    if (isset($existingEmails[$finalEmail])) {
                        $finalEmail = "wp_{$uid}_{$baseSlug}@migrated.thuhashop.com";
                    }
                }

                // Build clean display name
                $name = trim((string) ($row['display_name'] ?? ''));
                if ($name === '') {
                    $name = trim(($meta['first_name'] ?? '') . ' ' . ($meta['last_name'] ?? ''));
                }
                if ($name === '') {
                    $name = trim((string) ($row['user_login'] ?? '')) ?: 'Student';
                }
                $name = mb_substr($name, 0, 250);

                // Generate sequential unique registration number in memory
                do {
                    $regNo = $regPrefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
                    $nextSeq++;
                } while (isset($existingRegNos[$regNo]));
                $existingRegNos[$regNo] = true;

                $createdAt = $this->sanitizeTimestamp($row['user_registered'] ?? null, $now);

                $toInsert[] = [
                    'name' => $name,
                    'phone' => $normalizedPhone,
                    'registration_number' => $regNo,
                    'email' => $finalEmail,
                    'password' => (string) ($row['user_pass'] ?? ''),
                    'role' => User::ROLE_STUDENT,
                    'status' => User::STATUS_ACTIVE,
                    'created_at' => $createdAt,
                    'updated_at' => $now,
                ];

                if ($normalizedPhone) {
                    $existingPhones[$normalizedPhone] = true;
                    $importedWithPhone++;
                } else {
                    $importedEmailOnly++;
                }
                $existingEmails[$finalEmail] = true;
            }

            if (! empty($toInsert)) {
                DB::table('users')->insert($toInsert);
            }

            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
        }

        $totalImported = $importedWithPhone + $importedEmailOnly;
        $finalLaravelCount = DB::table('users')->count();

        $this->info('WordPress user migration completed safely (read-only on source)!');
        $this->line("Total WP users scanned: {$processed}");
        $this->line("Imported (with phone): {$importedWithPhone}");
        $this->line("Imported (email-only): {$importedEmailOnly}");
        $this->line("Total newly imported: {$totalImported}");
        $this->line("Skipped (already exists): {$skipped}");
        $this->line("Invalid (neither phone nor valid email): {$invalid}");
        $this->line("Total users now in main.thuhashop.com: {$finalLaravelCount}");

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $meta
     */
    protected function extractNormalizedPhone(array $row, array $meta): ?string
    {
        $candidates = [];

        if (! empty($meta['digits_phone'])) {
            $candidates[] = $meta['digits_phone'];
        }
        if (! empty($meta['digits_phone_no'])) {
            if (! empty($meta['digt_countrycode'])) {
                $candidates[] = $meta['digt_countrycode'] . $meta['digits_phone_no'];
            }
            $candidates[] = $meta['digits_phone_no'];
        }
        foreach (['billing_phone', 'phone', 'phone_number', 'mobile', 'mobile_number', 'user_phone', '_tutor_profile_phone_number'] as $k) {
            if (! empty($meta[$k])) {
                $candidates[] = $meta[$k];
            }
        }
        if (! empty($row['user_login'])) {
            $candidates[] = (string) $row['user_login'];
        }

        foreach ($candidates as $raw) {
            $norm = User::normalizePhone($raw);
            if ($norm && User::isValidPhoneNumber($norm)) {
                return $norm;
            }
        }

        return null;
    }

    protected function sanitizeTimestamp(?string $ts, string $fallback): string
    {
        if (empty($ts) || str_starts_with($ts, '0000-00-00')) {
            return $fallback;
        }
        $parsed = strtotime($ts);
        return $parsed !== false ? date('Y-m-d H:i:s', $parsed) : $fallback;
    }

    protected function migrateFromFile(string $filePath): int
    {
        if (! file_exists($filePath)) {
            $this->error("File not found: {$filePath}");
            return Command::FAILURE;
        }

        $data = json_decode((string) file_get_contents($filePath), true);
        if (! is_array($data)) {
            $this->error('Invalid JSON file format.');
            return Command::FAILURE;
        }

        $imported = 0;
        $skipped = 0;
        $now = now()->toDateTimeString();

        foreach ($data as $row) {
            $phone = $this->extractNormalizedPhone($row, $row);
            $email = ! empty($row['user_email']) ? strtolower(trim((string) $row['user_email'])) : null;

            if (! $phone && ! $email) {
                continue;
            }
            if ($phone && DB::table('users')->where('phone', $phone)->exists()) {
                $skipped++;
                continue;
            }
            if (! $phone && $email && DB::table('users')->where('email', $email)->exists()) {
                $skipped++;
                continue;
            }

            $finalEmail = $email && ! DB::table('users')->where('email', $email)->exists()
                ? $email
                : (ltrim((string) $phone, '+') . '@migrated.thuhashop.com');

            DB::table('users')->insert([
                'name' => trim((string) ($row['display_name'] ?? 'Student')) ?: 'Student',
                'phone' => $phone,
                'registration_number' => User::generateUniqueRegistrationNumber(),
                'email' => $finalEmail,
                'password' => (string) ($row['user_pass'] ?? $row['password'] ?? ''),
                'role' => User::ROLE_STUDENT,
                'status' => User::STATUS_ACTIVE,
                'created_at' => $this->sanitizeTimestamp($row['user_registered'] ?? null, $now),
                'updated_at' => $now,
            ]);
            $imported++;
        }

        $this->info("File migration completed! Imported: {$imported}, Skipped: {$skipped}");
        return Command::SUCCESS;
    }
}
