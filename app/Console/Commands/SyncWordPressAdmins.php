<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

class SyncWordPressAdmins extends Command
{
    protected $signature = 'sync:wordpress-admins
                            {--wp-config=/home/u825551938/domains/thuhashop.com/public_html/wp-config.php : Path to source WordPress wp-config.php (read-only)}';

    protected $description = 'Safely read WordPress administrator users (read-only) and grant them admin role in main.thuhashop.com';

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
    ];

    public function handle(): int
    {
        $wpConfigPath = (string) $this->option('wp-config');
        $conn = $this->parseWpConfig($wpConfigPath);
        if (! $conn) {
            return Command::FAILURE;
        }

        $prefix = $conn['prefix'];
        if (! preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
            $this->error('Invalid WordPress table prefix.');
            return Command::FAILURE;
        }

        $usersTable = "`{$prefix}users`";
        $metaTable = "`{$prefix}usermeta`";
        $capKey = "{$prefix}capabilities";

        try {
            $dsn = "mysql:host={$conn['host']};port={$conn['port']};dbname={$conn['database']};charset=utf8mb4";
            $pdo = new PDO($dsn, $conn['username'], $conn['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            // Strictly read-only session on live thuhashop.com database
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        } catch (\Throwable $e) {
            $this->error('WP DB connection failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        // Fetch only capability rows mentioning administrator
        $capStmt = $pdo->prepare(
            "SELECT user_id, meta_value FROM {$metaTable} WHERE meta_key = ? AND meta_value LIKE '%administrator%'"
        );
        $capStmt->execute([$capKey]);
        $capRows = $capStmt->fetchAll();

        $adminWpIds = [];
        foreach ($capRows as $cr) {
            $raw = (string) ($cr['meta_value'] ?? '');
            $caps = @unserialize($raw, ['allowed_classes' => false]);
            if (is_array($caps) && ! empty($caps['administrator'])) {
                $adminWpIds[] = (int) $cr['user_id'];
            }
        }
        $adminWpIds = array_values(array_unique(array_filter($adminWpIds)));

        $summary = [
            'synced_at' => now()->toIso8601String(),
            'wp_admins_found' => count($adminWpIds),
            'promoted' => 0,
            'already_admin' => 0,
            'newly_imported' => 0,
            'total_admins_now' => 0,
            'items' => [],
        ];

        if (! empty($adminWpIds)) {
            $inIds = implode(',', array_map('intval', $adminWpIds));
            $wpUsers = $pdo->query(
                "SELECT ID, user_login, user_email, user_pass, display_name, user_registered FROM {$usersTable} WHERE ID IN ({$inIds}) ORDER BY ID ASC"
            )->fetchAll();

            // Fetch phone meta for these admins
            $metaPlaceholders = implode(',', array_fill(0, count($this->phoneMetaKeys), '?'));
            $metaStmt = $pdo->prepare(
                "SELECT user_id, meta_key, meta_value FROM {$metaTable} WHERE user_id IN ({$inIds}) AND meta_key IN ({$metaPlaceholders})"
            );
            $metaStmt->execute($this->phoneMetaKeys);
            $metaByUser = [];
            foreach ($metaStmt->fetchAll() as $mr) {
                $metaByUser[(int) $mr['user_id']][(string) $mr['meta_key']] = (string) ($mr['meta_value'] ?? '');
            }

            $now = now()->toDateTimeString();

            foreach ($wpUsers as $wu) {
                $wpId = (int) $wu['ID'];
                $email = ! empty($wu['user_email']) ? strtolower(trim((string) $wu['user_email'])) : null;
                $meta = $metaByUser[$wpId] ?? [];
                $phone = $this->extractNormalizedPhone($wu, $meta);
                $syntheticPhone = 'wp-' . $wpId;
                $displayName = trim((string) ($wu['display_name'] ?: $wu['user_login'] ?: 'Admin'));

                $matched = null;
                if ($email) {
                    $matched = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->first();
                }
                if (! $matched && $phone) {
                    $matched = DB::table('users')->where('phone', $phone)->first();
                }
                if (! $matched) {
                    $matched = DB::table('users')->where('phone', $syntheticPhone)->first();
                }

                if ($matched) {
                    if ($matched->role === User::ROLE_ADMIN) {
                        if ($matched->status !== User::STATUS_ACTIVE) {
                            DB::table('users')->where('id', $matched->id)->update([
                                'status' => User::STATUS_ACTIVE,
                                'updated_at' => $now,
                            ]);
                        }
                        $summary['already_admin']++;
                        $summary['items'][] = [
                            'wp_id' => $wpId,
                            'laravel_id' => $matched->id,
                            'name' => $matched->name,
                            'action' => 'already_admin',
                        ];
                    } else {
                        DB::table('users')->where('id', $matched->id)->update([
                            'role' => User::ROLE_ADMIN,
                            'status' => User::STATUS_ACTIVE,
                            'updated_at' => $now,
                        ]);
                        $summary['promoted']++;
                        $summary['items'][] = [
                            'wp_id' => $wpId,
                            'laravel_id' => $matched->id,
                            'name' => $matched->name,
                            'old_role' => $matched->role,
                            'action' => 'promoted_to_admin',
                        ];
                    }
                } else {
                    $finalPhone = $phone ?: $syntheticPhone;
                    if (DB::table('users')->where('phone', $finalPhone)->exists()) {
                        $finalPhone = $syntheticPhone;
                    }
                    $finalEmail = ($email && ! DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists())
                        ? $email
                        : ('wp-admin-' . $wpId . '@migrated.thuhashop.com');

                    $newId = DB::table('users')->insertGetId([
                        'name' => $displayName,
                        'phone' => $finalPhone,
                        'registration_number' => User::generateUniqueRegistrationNumber(),
                        'email' => $finalEmail,
                        'password' => (string) ($wu['user_pass'] ?? ''),
                        'role' => User::ROLE_ADMIN,
                        'status' => User::STATUS_ACTIVE,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $summary['newly_imported']++;
                    $summary['items'][] = [
                        'wp_id' => $wpId,
                        'laravel_id' => $newId,
                        'name' => $displayName,
                        'action' => 'imported_as_admin',
                    ];
                }
            }
        }

        $summary['total_admins_now'] = DB::table('users')->where('role', User::ROLE_ADMIN)->count();

        // Save non-PII summary to private storage/logs and print to stdout for cron output
        $json = json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        @file_put_contents(storage_path('logs/wp-admin-sync.json'), $json);

        $this->info('WordPress admin sync complete!');
        $this->line($json);

        return Command::SUCCESS;
    }

    /**
     * @return array{host:string,port:int,database:string,username:string,password:string,prefix:string}|null
     */
    protected function parseWpConfig(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read wp-config.php at: {$path}");
            return null;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            $this->error('Failed reading wp-config.php');
            return null;
        }

        $extract = static function (string $name, string $src): ?string {
            if (preg_match("/define\s*\(\s*['\"]" . preg_quote($name, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                return $m[1];
            }
            return null;
        };

        $dbName = $extract('DB_NAME', $content);
        $dbUser = $extract('DB_USER', $content);
        $dbPass = $extract('DB_PASSWORD', $content) ?? '';
        $dbHostRaw = $extract('DB_HOST', $content) ?: '127.0.0.1';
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
            $this->error('Could not parse DB credentials from wp-config.php');
            return null;
        }

        return [
            'host' => $host,
            'port' => $port,
            'database' => $dbName,
            'username' => $dbUser,
            'password' => $dbPass,
            'prefix' => $prefix,
        ];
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
}
