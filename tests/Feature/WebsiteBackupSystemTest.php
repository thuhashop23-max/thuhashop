<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class WebsiteBackupSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // Clean up any backup files created during tests
        foreach (Backup::all() as $backup) {
            $path = $backup->absoluteFilePath();
            if ($path && is_file($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    public function test_admin_can_create_download_and_delete_full_website_and_database_backup(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000001']);
        Sanctum::actingAs($admin);

        // Create a full backup (exclude vendor in unit test to run fast, verifies DB + full website files)
        $res = $this->postJson('/api/admin/backups', [
            'scope' => 'full',
            'include_vendor' => false,
            'note' => 'Migration test backup',
        ]);

        $res->assertCreated()
            ->assertJsonPath('backup.scope', 'full')
            ->assertJsonPath('backup.status', 'completed')
            ->assertJsonPath('backup.local_exists', true);

        $backupId = $res->json('backup.id');
        $backup = Backup::findOrFail($backupId);
        $archivePath = $backup->absoluteFilePath();

        $this->assertNotNull($archivePath);
        $this->assertFileExists($archivePath);
        $this->assertGreaterThan(0, $backup->size_bytes);
        $this->assertGreaterThan(0, $backup->tables_count);
        $this->assertGreaterThan(10, $backup->files_count);

        // Verify archive contents when ZipArchive is available
        if (class_exists(ZipArchive::class) && str_ends_with($archivePath, '.zip')) {
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($archivePath) === true);

            $this->assertNotFalse($zip->locateName('manifest.json'), 'manifest.json must exist in backup');
            $this->assertNotFalse($zip->locateName('database/database.sql'), 'database/database.sql must exist in backup');
            $this->assertNotFalse($zip->locateName('RESTORE_DEPLOY_README.txt'), 'RESTORE_DEPLOY_README.txt must exist');
            $this->assertNotFalse($zip->locateName('website/artisan'), 'website/artisan must exist');
            $this->assertNotFalse($zip->locateName('website/composer.json'), 'website/composer.json must exist');

            // Ensure database SQL dump actually contains the users table and our admin row
            $sqlContent = $zip->getFromName('database/database.sql');
            $this->assertStringContainsString('users', $sqlContent);
            $this->assertStringContainsString('01700000001', $sqlContent);

            // Ensure backup directory, .git, and node_modules are NEVER archived recursively
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                $this->assertStringNotContainsString('storage/app/backups/', $entryName);
                $this->assertStringNotContainsString('node_modules/', $entryName);
                $this->assertStringNotContainsString('.git/', $entryName);
            }

            $zip->close();
        }

        // Generate signed download URL and download the file cleanly
        $linkRes = $this->postJson("/api/admin/backups/{$backupId}/download-link");
        $linkRes->assertOk()->assertJsonStructure(['download_url', 'filename', 'size_bytes']);

        $downloadUrl = $linkRes->json('download_url');
        $downloadRes = $this->get($downloadUrl);
        $downloadRes->assertOk();

        // Delete backup and verify file removed from disk
        $this->deleteJson("/api/admin/backups/{$backupId}")->assertOk();
        $this->assertFileDoesNotExist($archivePath);
        $this->assertDatabaseMissing('backups', ['id' => $backupId]);
    }

    public function test_schedule_backup_settings_and_google_drive_oauth_and_upload_flow(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000001']);
        Sanctum::actingAs($admin);

        // Save Google OAuth credentials + Weekly schedule
        $saveRes = $this->putJson('/api/admin/backups/settings', [
            'google_client_id' => 'test-client-id.apps.googleusercontent.com',
            'google_client_secret' => 'GOCSPX-test-secret-value',
            'google_drive_folder_name' => 'MonologueEdu Backups',
            'schedule_enabled' => true,
            'schedule_frequency' => 'weekly',
            'schedule_time' => '03:00',
            'schedule_scope' => 'database',
            'schedule_upload_to_drive' => true,
            'local_retention_count' => 5,
            'drive_retention_count' => 10,
        ]);

        $saveRes->assertOk()
            ->assertJsonPath('settings.has_google_credentials', true)
            ->assertJsonPath('settings.schedule_enabled', true)
            ->assertJsonPath('settings.schedule_frequency', 'weekly')
            ->assertJsonPath('settings.schedule_interval_days', 7);

        $this->assertNotNull($saveRes->json('settings.next_scheduled_run_at'));

        // Test Custom Days (e.g. every 3 days) & Monthly & Daily
        $this->putJson('/api/admin/backups/settings', [
            'schedule_enabled' => true,
            'schedule_frequency' => 'custom_days',
            'schedule_interval_days' => 3,
        ])->assertOk()
            ->assertJsonPath('settings.schedule_frequency', 'custom_days')
            ->assertJsonPath('settings.schedule_interval_days', 3);

        $this->putJson('/api/admin/backups/settings', [
            'schedule_enabled' => true,
            'schedule_frequency' => 'monthly',
        ])->assertOk()
            ->assertJsonPath('settings.schedule_frequency', 'monthly')
            ->assertJsonPath('settings.schedule_interval_days', 30);

        $this->putJson('/api/admin/backups/settings', [
            'schedule_enabled' => true,
            'schedule_frequency' => 'daily',
        ])->assertOk()
            ->assertJsonPath('settings.schedule_frequency', 'daily')
            ->assertJsonPath('settings.schedule_interval_days', 1);

        // Request "Continue with Google" OAuth URL
        $authRes = $this->getJson('/api/admin/backups/google-drive/auth-url');
        $authRes->assertOk();
        $authUrl = $authRes->json('auth_url');
        $this->assertStringContainsString('accounts.google.com/o/oauth2/v2/auth', $authUrl);
        $this->assertStringContainsString('access_type=offline', $authUrl);

        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $queryParams);
        $state = $queryParams['state'] ?? '';
        $this->assertNotEmpty($state);

        // Mock Google OAuth token exchange, userinfo, Drive folder creation, and resumable upload
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token',
                'refresh_token' => 'fake-refresh-token',
                'expires_in' => 3600,
            ], 200),
            'www.googleapis.com/oauth2/v2/userinfo' => Http::response([
                'email' => 'admin@monologueedu.com',
                'name' => 'Monologue Admin',
            ], 200),
            'www.googleapis.com/drive/v3/files*' => Http::response([
                'id' => 'folder_12345',
                'name' => 'MonologueEdu Backups',
                'trashed' => false,
                'files' => [['id' => 'folder_12345', 'name' => 'MonologueEdu Backups']],
            ], 200),
            'www.googleapis.com/upload/drive/v3/files*' => Http::response('', 200, [
                'Location' => 'https://upload.example.test/resumable-session-1',
            ]),
            'upload.example.test/resumable-session-1' => Http::response([
                'id' => 'drive_file_999',
                'name' => 'backup.zip',
                'webViewLink' => 'https://drive.google.com/file/d/drive_file_999/view',
            ], 200),
        ]);

        // Hit OAuth callback
        $cbRes = $this->get("/api/admin/backups/google-drive/callback?code=fake-code&state={$state}");
        $cbRes->assertRedirect('/admin/settings/backup?gdrive=connected');

        $settings = BackupSetting::current()->fresh();
        $this->assertTrue($settings->google_connected);
        $this->assertSame('admin@monologueedu.com', $settings->google_account_email);

        // Run scheduled backup now (creates DB backup & uploads automatically to Google Drive!)
        $runRes = $this->postJson('/api/admin/backups/run-scheduled-now');
        $runRes->assertOk();

        $latestBackup = Backup::latest('id')->first();
        $this->assertNotNull($latestBackup);
        $this->assertSame(Backup::TRIGGER_SCHEDULED, $latestBackup->trigger_type);
        $this->assertTrue($latestBackup->google_drive_uploaded);
        $this->assertSame('drive_file_999', $latestBackup->google_drive_file_id);
    }
}
