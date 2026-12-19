<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class ShiftToRootDomain extends Command
{
    protected $signature = 'shift:to-root-domain
                            {--dry-run : Show what would be done without modifying files}';

    protected $description = 'Safely shift the Laravel LMS from main.thuhashop.com to thuhashop.com while keeping beta.thuhashop.com, next.thuhashop.com, and main/ completely intact.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $domainRoot = '/home/u825551938/domains/thuhashop.com';
        $publicHtml = $domainRoot . '/public_html';
        $backupDir = $domainRoot . '/old-wp-backup-' . date('Ymd_His');
        $envFile = $domainRoot . '/.main-env/.env';

        if (! is_dir($publicHtml) || ! is_dir($publicHtml . '/main/public')) {
            $this->error("Expected directories missing under {$publicHtml}");
            return self::FAILURE;
        }

        // Protected directories/files inside public_html that must NEVER be moved or deleted
        $protected = [
            '.',
            '..',
            'beta',
            'main',
            'next',
            '.private',
        ];

        $entries = scandir($publicHtml);
        if ($entries === false) {
            $this->error("Cannot read directory: {$publicHtml}");
            return self::FAILURE;
        }

        $toBackup = [];
        foreach ($entries as $entry) {
            if (in_array($entry, $protected, true)) {
                continue;
            }
            $toBackup[] = $entry;
        }

        $this->info('Protected (UNTOUCHED): beta/, main/, next/, .private/');
        $this->info('Old root entries to move to backup (' . count($toBackup) . '): ' . implode(', ', $toBackup));

        if ($dryRun) {
            $this->info("DRY RUN: Would backup to {$backupDir}, create index.php & .htaccess, and update .env.");
            return self::SUCCESS;
        }

        if (! empty($toBackup)) {
            if (! is_dir($backupDir) && ! mkdir($backupDir, 0755, true)) {
                $this->error("Failed to create backup directory: {$backupDir}");
                return self::FAILURE;
            }

            foreach ($toBackup as $entry) {
                $src = $publicHtml . '/' . $entry;
                $dst = $backupDir . '/' . $entry;
                if (! @rename($src, $dst)) {
                    $this->error("Failed to move {$src} -> {$dst}");
                    return self::FAILURE;
                }
            }
            $this->info("Moved old WordPress root files safely to: {$backupDir}");
        }

        // Write root front controller pointing to main/public/index.php
        $indexContent = <<<'PHP'
<?php

require __DIR__ . '/main/public/index.php';

PHP;
        file_put_contents($publicHtml . '/index.php', $indexContent);
        $this->info('Created public_html/index.php -> main/public/index.php');

        // Write clean root .htaccess serving static files from main/public/ and routing app requests to index.php
        $htaccessContent = <<<'HTACCESS'
<IfModule mod_rewrite.c>
    <IfModule mod_negotiation.c>
        Options -MultiViews -Indexes
    </IfModule>

    RewriteEngine On

    # Block direct web access to Laravel internals inside main/ and hidden files
    RewriteRule ^main/(?:app|bootstrap|config|database|resources|routes|storage/app/private|storage/framework|storage/logs|vendor)(?:/|$) - [F,L,NC]
    RewriteRule (^|/)\. - [F,L]

    # Never rewrite subdomain directories
    RewriteRule ^(?:beta|next)(?:/|$) - [L]

    # Preserve Authorization & XSRF headers
    RewriteCond %{HTTP:Authorization} .
    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
    RewriteCond %{HTTP:x-xsrf-token} .
    RewriteRule .* - [E=HTTP_X_XSRF_TOKEN:%{HTTP:X-XSRF-Token}]

    # Serve existing static files directly from main/public/
    RewriteCond %{REQUEST_URI} !^/main/public/
    RewriteCond %{DOCUMENT_ROOT}/main/public/$1 -f
    RewriteRule ^(.*)$ main/public/$1 [L]

    # Send all other requests to Laravel root front controller
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^ index.php [L]
</IfModule>
HTACCESS;
        file_put_contents($publicHtml . '/.htaccess', $htaccessContent . "\n");
        $this->info('Created public_html/.htaccess');

        // Safely update .main-env/.env for thuhashop.com (without printing secrets)
        if (is_file($envFile) && is_writable($envFile)) {
            $env = file_get_contents($envFile);
            if ($env !== false) {
                $envBackup = $domainRoot . '/.main-env/.env.bak-' . date('Ymd_His');
                file_put_contents($envBackup, $env);

                $env = preg_replace('/^APP_URL=.*$/m', 'APP_URL=https://thuhashop.com', $env);
                if (preg_match('/^SANCTUM_STATEFUL_DOMAINS=.*$/m', $env)) {
                    $env = preg_replace(
                        '/^SANCTUM_STATEFUL_DOMAINS=.*$/m',
                        'SANCTUM_STATEFUL_DOMAINS=thuhashop.com,www.thuhashop.com,main.thuhashop.com',
                        $env
                    );
                } else {
                    $env .= "\nSANCTUM_STATEFUL_DOMAINS=thuhashop.com,www.thuhashop.com,main.thuhashop.com\n";
                }

                file_put_contents($envFile, $env);
                $this->info('Updated .main-env/.env (APP_URL=https://thuhashop.com, backup saved).');
            }
        } else {
            $this->warn("Could not write .env at {$envFile} (skipped).");
        }

        // Refresh Laravel caches
        try {
            Artisan::call('optimize:clear');
            $this->info('Cleared Laravel caches (optimize:clear).');
        } catch (\Throwable $e) {
            $this->warn('Cache clear warning: ' . $e->getMessage());
        }

        // Verify beta/wp-config.php still exists and is intact
        $betaOk = is_file($publicHtml . '/beta/wp-config.php');
        $this->info('beta/wp-config.php intact: ' . ($betaOk ? 'YES' : 'NO'));

        return self::SUCCESS;
    }
}
