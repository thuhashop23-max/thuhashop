<?php

namespace App\Console\Commands;

use App\Models\WebsiteSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use PDO;

class SyncSslcommerzFromWordPress extends Command
{
    protected $signature = 'sslcommerz:sync-from-wp
                            {--wp-config=/home/u825551938/domains/thuhashop.com/public_html/wp-config.php : Path to source WordPress wp-config.php (read-only)}';

    protected $description = 'Read SSLCommerz credentials from live WordPress (read-only) and save them into website_settings.sslcommerz_settings.';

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

        $stmt = $pdo->prepare("SELECT option_name, option_value FROM `{$optionsTable}` WHERE option_name LIKE '%sslcommerz%' OR option_name LIKE '%sslcz%' OR option_name LIKE '%easycheckout%'");
        $stmt->execute();
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            $this->warn("No SSLCommerz options found in {$optionsTable}.");
            return self::FAILURE;
        }

        $parsed = null;
        $sourceOption = null;
        $foundOptionNames = [];

        foreach ($rows as $row) {
            $name = (string) $row['option_name'];
            $foundOptionNames[] = $name;
            $val = @unserialize((string) $row['option_value'], ['allowed_classes' => false]);
            if (! is_array($val)) {
                $decoded = json_decode((string) $row['option_value'], true);
                if (is_array($decoded)) {
                    $val = $decoded;
                }
            }
            if (is_array($val) && (isset($val['store_id']) || isset($val['store_password']) || isset($val['store_passwd']))) {
                $parsed = $val;
                $sourceOption = $name;
                break;
            }
        }

        $this->line('Found option keys: ' . implode(', ', $foundOptionNames));

        if (! $parsed) {
            $this->error('Could not locate store_id/store_password array in WordPress options.');
            return self::FAILURE;
        }

        $storeId = trim((string) ($parsed['store_id'] ?? ''));
        $storePassword = trim((string) ($parsed['store_password'] ?? $parsed['store_passwd'] ?? ''));
        $isSandbox = ($parsed['testmode'] ?? 'no') === 'yes' || ($parsed['testmode'] ?? false) === true;
        $isEnabled = ($parsed['enabled'] ?? 'yes') === 'yes' || ($parsed['enabled'] ?? false) === true;
        $title = trim((string) ($parsed['title'] ?? ''));
        $description = trim((string) ($parsed['description'] ?? ''));

        if ($storeId === '' || $storePassword === '') {
            $this->error("Source option '{$sourceOption}' has empty store_id or store_password.");
            return self::FAILURE;
        }

        $setting = WebsiteSetting::firstOrCreate([], [
            'site_name' => 'EdGenie',
            'sslcommerz_settings' => WebsiteSetting::defaultSslcommerzSettings(),
        ]);

        $current = is_array($setting->sslcommerz_settings) ? $setting->sslcommerz_settings : WebsiteSetting::defaultSslcommerzSettings();

        $updated = array_merge($current, [
            'enabled' => $isEnabled,
            'environment' => $isSandbox ? 'sandbox' : 'live',
            'display_name' => $title !== '' ? $title : ($current['display_name'] ?? 'Pay Online'),
            'description' => $description !== '' ? $description : ($current['description'] ?? 'Credit/Debit Card, bKash, Nagad, Rocket or Net Banking via SSLCommerz'),
        ]);

        if ($isSandbox) {
            $updated['sandbox_store_id'] = $storeId;
            $updated['sandbox_store_password'] = $storePassword;
        } else {
            $updated['live_store_id'] = $storeId;
            $updated['live_store_password'] = $storePassword;
        }

        $setting->sslcommerz_settings = $updated;
        $setting->save();

        Cache::forget('website_settings_public');

        $maskedId = strlen($storeId) > 4 ? substr($storeId, 0, 3) . '***' . substr($storeId, -2) : '***';
        $this->info("Synced SSLCommerz from option '{$sourceOption}' (read-only).");
        $this->info('Environment: ' . $updated['environment']);
        $this->info('Enabled: ' . ($updated['enabled'] ? 'true' : 'false'));
        $this->info("Store ID: {$maskedId} (length " . strlen($storeId) . ')');
        $this->info('Store Password length: ' . strlen($storePassword));

        return self::SUCCESS;
    }

    protected function parseWpConfig(string $path): ?array
    {
        if (! is_readable($path)) {
            return null;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }

        $extract = function (string $key) use ($content): ?string {
            if (preg_match("/define\s*\(\s*['\"]{$key}['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $content, $m)) {
                return $m[1];
            }
            return null;
        };

        $db = $extract('DB_NAME');
        $user = $extract('DB_USER');
        $pass = $extract('DB_PASSWORD') ?? '';
        $host = $extract('DB_HOST') ?? '127.0.0.1';
        $prefix = 'wp_';
        if (preg_match("/\\\$table_prefix\s*=\s*['\"]([^'\"]+)['\"]/", $content, $pm)) {
            $prefix = $pm[1];
        }

        if (! $db || ! $user) {
            return null;
        }

        return [
            'database' => $db,
            'username' => $user,
            'password' => $pass,
            'host' => $host,
            'prefix' => $prefix,
        ];
    }
}
