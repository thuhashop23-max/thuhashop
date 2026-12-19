<?php

namespace App\Console\Commands;

use App\Models\SmsSetting;
use App\Services\GreenWebSmsService;
use Illuminate\Console\Command;
use PDO;

class SyncGreenWebFromWordPress extends Command
{
    protected $signature = 'sms:sync-greenweb-from-wp
                            {--wp-config=/home/u825551938/domains/thuhashop.com/public_html/beta/wp-config.php : Path to beta WordPress wp-config.php (read-only)}
                            {--dry-run : Only inspect matching option names without saving}';

    protected $description = 'Read GreenWeb SMS credentials from beta.thuhashop.com WordPress DB (read-only) and connect them to SmsSetting.';

    public function handle(): int
    {
        $wpConfigPath = (string) $this->option('wp-config');
        $conn = $this->parseWpConfig($wpConfigPath);
        if (! $conn) {
            $this->error("Failed to read/parse wp-config.php at: {$wpConfigPath}");
            return self::FAILURE;
        }

        $pdo = new PDO(
            "mysql:host={$conn['host']};dbname={$conn['database']};charset=utf8mb4",
            $conn['username'],
            $conn['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );

        $prefix = $conn['prefix'];
        $optionsTable = $prefix . 'options';

        // Strict read-only SELECT for SMS / GreenWeb / OTP options
        $stmt = $pdo->prepare(
            "SELECT option_name, option_value FROM `{$optionsTable}`
             WHERE option_name LIKE '%greenweb%'
                OR option_name LIKE '%green_web%'
                OR option_name LIKE '%gw_%'
                OR option_name LIKE '%bdbulksms%'
                OR option_name LIKE '%bulksms%'
                OR option_name LIKE '%sms%'
                OR option_name LIKE '%otp%'
                OR option_name LIKE '%digits%'
                OR option_value LIKE '%greenweb%'
             LIMIT 100"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $foundNames = array_map(fn ($r) => (string) $r['option_name'], $rows);
        $this->line('Matching option keys (' . count($foundNames) . '): ' . implode(', ', array_slice($foundNames, 0, 40)));

        $token = null;
        $senderId = null;
        $sourceOption = null;

        // First pass: check options specifically referencing greenweb
        foreach ($rows as $row) {
            $name = strtolower((string) $row['option_name']);
            $raw = (string) $row['option_value'];
            $isGreenWebHint = str_contains($name, 'greenweb')
                || str_contains($name, 'green_web')
                || str_contains($name, 'bdbulksms')
                || str_contains($name, 'sms')
                || str_contains(strtolower($raw), 'greenweb');

            if (! $isGreenWebHint) {
                continue;
            }

            $extracted = $this->extractTokenAndSender($name, $raw);
            if ($extracted['token']) {
                $token = $extracted['token'];
                $senderId = $extracted['sender_id'] ?? $senderId;
                $sourceOption = (string) $row['option_name'];
                break;
            }
            if (! $senderId && $extracted['sender_id']) {
                $senderId = $extracted['sender_id'];
            }
        }

        // Also check wp_options directly for a GreenWeb token format inside any option mentioning sms/gateway/api
        if (! $token) {
            $this->warn('No GreenWeb token found in matched options.');
            // List candidate keys inside serialized SMS/OTP arrays (keys only, never secret values)
            foreach ($rows as $row) {
                $raw = (string) $row['option_value'];
                $arr = @unserialize($raw, ['allowed_classes' => false]);
                if (! is_array($arr)) {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $arr = $decoded;
                    }
                }
                if (is_array($arr) && (str_contains(strtolower($row['option_name']), 'sms') || str_contains(strtolower($raw), 'greenweb'))) {
                    $keys = array_keys($arr);
                    $this->line('  Keys in ' . $row['option_name'] . ': ' . implode(', ', array_slice($keys, 0, 25)));
                }
            }
            return self::FAILURE;
        }

        $masked = strlen($token) > 8
            ? substr($token, 0, 4) . str_repeat('*', max(4, strlen($token) - 8)) . substr($token, -4)
            : '********';

        $this->info("Found GreenWeb token in option '{$sourceOption}': {$masked} (len=" . strlen($token) . ')');
        if ($senderId) {
            $this->info("Found Sender ID: {$senderId}");
        }

        if ($this->option('dry-run')) {
            $this->info('Dry-run mode: no changes saved.');
            return self::SUCCESS;
        }

        $setting = SmsSetting::current();
        $setting->provider = 'greenweb';
        $setting->api_token = $token;
        if ($senderId) {
            $setting->sender_id = $senderId;
        }
        $setting->sms_enabled = true;
        $setting->save();

        $this->info('Saved GreenWeb credentials to sms_settings and enabled SMS gateway.');

        // Test live balance against GreenWeb API (read-only)
        try {
            $service = new GreenWebSmsService();
            $balance = $service->checkBalance();
            $this->info('GreenWeb Balance Check: ' . json_encode($balance, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            $this->warn('Balance check error: ' . $e->getMessage());
        }

        return self::SUCCESS;
    }

    private function extractTokenAndSender(string $optionName, string $raw): array
    {
        $token = null;
        $senderId = null;

        $unserialized = @unserialize($raw, ['allowed_classes' => false]);
        if (! is_array($unserialized)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $unserialized = $decoded;
            }
        }

        if (is_array($unserialized)) {
            $this->walkForToken($unserialized, $token, $senderId);
            return ['token' => $token, 'sender_id' => $senderId];
        }

        $trimmed = trim($raw);
        if (
            (str_contains($optionName, 'token') || str_contains($optionName, 'api_key') || str_contains($optionName, 'apikey'))
            && $trimmed !== ''
            && strlen($trimmed) >= 16
            && ! str_contains($trimmed, ' ')
        ) {
            return ['token' => $trimmed, 'sender_id' => null];
        }

        return ['token' => null, 'sender_id' => null];
    }

    private function walkForToken(array $data, ?string &$token, ?string &$senderId): void
    {
        foreach ($data as $key => $val) {
            $k = strtolower((string) $key);
            if (is_array($val)) {
                $this->walkForToken($val, $token, $senderId);
                continue;
            }
            if (! is_string($val) && ! is_numeric($val)) {
                continue;
            }
            $s = trim((string) $val);
            if ($s === '') {
                continue;
            }

            if (
                ! $token
                && (str_contains($k, 'greenweb') || str_contains($k, 'token') || str_contains($k, 'api_key') || str_contains($k, 'apikey') || str_contains($k, 'access_key'))
                && strlen($s) >= 20
                && strlen($s) <= 120
                && ! str_contains($s, 'http')
                && ! str_contains($s, ' ')
                && preg_match('/^[A-Za-z0-9_\-]+$/', $s)
            ) {
                $token = $s;
            }

            if (
                ! $senderId
                && (str_contains($k, 'sender') || str_contains($k, 'masking'))
                && strlen($s) <= 20
                && ! str_contains($s, 'http')
            ) {
                $senderId = $s;
            }
        }
    }

    private function parseWpConfig(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }

        $extract = static function (string $constant) use ($content): ?string {
            if (preg_match("/define\s*\(\s*['\"]" . preg_quote($constant, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $content, $m)) {
                return $m[1];
            }
            return null;
        };

        $database = $extract('DB_NAME');
        $username = $extract('DB_USER');
        $password = $extract('DB_PASSWORD');
        $host = $extract('DB_HOST') ?: '127.0.0.1';

        $prefix = 'wp_';
        if (preg_match('/\$table_prefix\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $content, $pm)) {
            $prefix = $pm[1];
        }

        if (! $database || ! $username) {
            return null;
        }

        return [
            'host' => $host,
            'database' => $database,
            'username' => $username,
            'password' => (string) $password,
            'prefix' => $prefix,
        ];
    }
}
