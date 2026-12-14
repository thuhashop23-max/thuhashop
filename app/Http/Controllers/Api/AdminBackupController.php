<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupSetting;
use App\Services\GoogleDriveBackupService;
use App\Services\ScheduledBackupRunner;
use App\Services\WebsiteBackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminBackupController extends Controller
{
    public function __construct(
        protected WebsiteBackupService $backupService,
        protected GoogleDriveBackupService $driveService,
        protected ScheduledBackupRunner $scheduledRunner
    ) {}

    /**
     * List all backups, current backup/schedule/Google Drive settings, and server diagnostics.
     */
    public function index(Request $request): JsonResponse
    {
        $settings = BackupSetting::current();

        $backups = Backup::with('creator:id,name,email')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(function (Backup $b) {
                $existsOnDisk = $b->hasLocalFileOnDisk();
                if ($b->local_exists !== $existsOnDisk) {
                    $b->updateQuietly(['local_exists' => $existsOnDisk]);
                    $b->local_exists = $existsOnDisk;
                }
                return $b;
            });

        $totalLocalSizeBytes = $backups
            ->where('local_exists', true)
            ->sum('size_bytes');

        $freeSpace = @disk_free_space(storage_path('app'));
        $requestRoot = $request->getSchemeAndHttpHost();

        return response()->json([
            'backups' => $backups,
            'settings' => $settings->toSafeArray(),
            'summary' => [
                'total_backups' => $backups->count(),
                'completed_backups' => $backups->where('status', Backup::STATUS_COMPLETED)->count(),
                'drive_backups' => $backups->where('google_drive_uploaded', true)->count(),
                'local_storage_bytes' => (int) $totalLocalSizeBytes,
                'local_storage_formatted' => $this->formatBytes((int) $totalLocalSizeBytes),
            ],
            'system_info' => [
                'php_version' => PHP_VERSION,
                'zip_archive_available' => class_exists(\ZipArchive::class),
                'database_driver' => config('database.default'),
                'app_url' => config('app.url'),
                'timezone' => config('app.timezone', 'Asia/Dhaka'),
                'disk_free_formatted' => $freeSpace !== false ? $this->formatBytes((int) $freeSpace) : 'N/A',
                'google_redirect_uri' => $this->driveService->getRedirectUri($requestRoot),
                'cron_command' => '*/5 * * * * /usr/bin/php ' . base_path('artisan') . ' schedule:run >> /dev/null 2>&1',
                'cron_webhook_url' => rtrim($requestRoot, '/') . '/api/cron/backup?token=' . $settings->cron_secret,
            ],
        ]);
    }

    /**
     * Create a full website + database (or database-only / files-only) backup immediately.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['nullable', 'in:full,database,files'],
            'include_vendor' => ['nullable', 'boolean'],
            'upload_to_drive' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:240'],
        ]);

        $scope = $validated['scope'] ?? Backup::SCOPE_FULL;
        $includeVendor = array_key_exists('include_vendor', $validated)
            ? (bool) $validated['include_vendor']
            : true;
        $uploadToDrive = (bool) ($validated['upload_to_drive'] ?? false);
        $note = $validated['note'] ?? null;

        try {
            $backup = $this->backupService->createBackup(
                scope: $scope,
                includeVendor: $includeVendor,
                triggerType: Backup::TRIGGER_MANUAL,
                scheduleLabel: null,
                createdBy: $request->user()?->id,
                note: $note
            );

            $driveWarning = null;
            if ($uploadToDrive) {
                $settings = BackupSetting::current();
                if ($settings->google_connected) {
                    try {
                        $backup = $this->driveService->uploadBackup($backup, $settings);
                        $this->driveService->enforceDriveRetention($settings);
                    } catch (\Throwable $e) {
                        $driveWarning = 'Local backup তৈরি হয়েছে, তবে Google Drive আপলোডে সমস্যা হয়েছে: ' . $e->getMessage();
                    }
                } else {
                    $driveWarning = 'Local backup তৈরি হয়েছে, তবে Google Drive এখনো কানেক্ট করা হয়নি।';
                }
            }

            $settings = BackupSetting::current();
            $this->backupService->enforceLocalRetention((int) ($settings->local_retention_count ?: 5));

            AuditLog::log('website_backup_created', 'Backup', $backup->id, null, [
                'filename' => $backup->filename,
                'scope' => $backup->scope,
                'size_bytes' => $backup->size_bytes,
                'google_drive_uploaded' => $backup->google_drive_uploaded,
            ]);

            return response()->json([
                'message' => $driveWarning
                    ? $driveWarning
                    : ($backup->google_drive_uploaded
                        ? 'সম্পূর্ণ ব্যাকআপ তৈরি হয়েছে এবং Google Drive-এ সফলভাবে আপলোড হয়েছে!'
                        : 'সম্পূর্ণ ব্যাকআপ সফলভাবে তৈরি হয়েছে! এখন ডাউনলোড করতে পারবেন।'),
                'warning' => $driveWarning,
                'backup' => $backup->fresh(['creator:id,name,email']),
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'ব্যাকআপ তৈরি করতে সমস্যা হয়েছে: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate a short-lived signed download URL so the browser natively streams the archive file.
     */
    public function createDownloadLink(Backup $backup): JsonResponse
    {
        if (! $backup->hasLocalFileOnDisk()) {
            return response()->json([
                'message' => 'এই ব্যাকআপ ফাইলটি লোকাল সার্ভারে পাওয়া যায়নি।',
            ], 404);
        }

        $signedUrl = URL::temporarySignedRoute(
            'backups.download.signed',
            now()->addMinutes(10),
            ['backup' => $backup->id]
        );

        return response()->json([
            'download_url' => $signedUrl,
            'filename' => $backup->filename,
            'size_bytes' => $backup->size_bytes,
        ]);
    }

    /**
     * Stream the backup archive file via temporary signed URL.
     */
    public function downloadSigned(Request $request, Backup $backup): BinaryFileResponse
    {
        if (! $request->hasValidSignature()) {
            abort(403, 'Download link has expired or is invalid. Please click Download again.');
        }

        $path = $backup->absoluteFilePath();
        if (! $path || ! is_file($path)) {
            abort(404, 'Backup file not found on disk.');
        }

        return response()->download($path, $backup->filename, [
            'Content-Type' => str_ends_with($backup->filename, '.zip') ? 'application/zip' : 'application/gzip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Upload an existing local backup to connected Google Drive.
     */
    public function uploadToDrive(Backup $backup): JsonResponse
    {
        $settings = BackupSetting::current();
        if (! $settings->google_connected) {
            return response()->json([
                'message' => 'Google Drive কানেক্ট করা নেই। আগে "Continue with Google" বাটনে ক্লিক করে Google Drive কানেক্ট করুন।',
            ], 422);
        }

        if (! $backup->hasLocalFileOnDisk()) {
            return response()->json([
                'message' => 'লোকাল ব্যাকআপ ফাইলটি পাওয়া যায়নি।',
            ], 404);
        }

        try {
            $backup = $this->driveService->uploadBackup($backup, $settings);
            $this->driveService->enforceDriveRetention($settings);

            return response()->json([
                'message' => 'ব্যাকআপটি সফলভাবে Google Drive-এ আপলোড হয়েছে!',
                'backup' => $backup->fresh(['creator:id,name,email']),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Google Drive আপলোড ব্যর্থ হয়েছে: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete a backup (local file, and optionally Google Drive copy).
     */
    public function destroy(Request $request, Backup $backup): JsonResponse
    {
        $deleteFromDrive = $request->boolean('delete_from_drive', false);

        if ($backup->hasLocalFileOnDisk()) {
            $this->backupService->deleteLocalFile($backup);
        }

        if ($deleteFromDrive && $backup->google_drive_file_id) {
            $this->driveService->deleteFile($backup->google_drive_file_id);
        }

        $filename = $backup->filename;
        $backup->delete();

        AuditLog::log('website_backup_deleted', 'Backup', $backup->id, null, [
            'filename' => $filename,
            'deleted_from_drive' => $deleteFromDrive,
        ]);

        return response()->json([
            'message' => 'ব্যাকআপটি সফলভাবে মুছে ফেলা হয়েছে।',
        ]);
    }

    /**
     * Save Scheduled Backup & Google OAuth configuration.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'google_client_id' => ['nullable', 'string', 'max:500'],
            'google_client_secret' => ['nullable', 'string', 'max:500'],
            'google_drive_folder_name' => ['nullable', 'string', 'max:120'],
            'schedule_enabled' => ['nullable', 'boolean'],
            'schedule_frequency' => ['nullable', 'in:daily,weekly,monthly,custom_days'],
            'schedule_interval_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'schedule_time' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'schedule_scope' => ['nullable', 'in:full,database,files'],
            'schedule_include_vendor' => ['nullable', 'boolean'],
            'schedule_upload_to_drive' => ['nullable', 'boolean'],
            'keep_local_after_drive_upload' => ['nullable', 'boolean'],
            'local_retention_count' => ['nullable', 'integer', 'min:1', 'max:30'],
            'drive_retention_count' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $settings = BackupSetting::current();

        if (array_key_exists('google_client_id', $validated)) {
            $settings->google_client_id = trim((string) $validated['google_client_id']) ?: null;
        }

        if (! empty($validated['google_client_secret'])) {
            $settings->setGoogleClientSecret($validated['google_client_secret']);
        }

        if (array_key_exists('google_drive_folder_name', $validated)) {
            $newFolderName = trim((string) $validated['google_drive_folder_name']) ?: 'MonologueEdu Backups';
            if ($newFolderName !== $settings->google_drive_folder_name) {
                $settings->google_drive_folder_name = $newFolderName;
                $settings->google_drive_folder_id = null; // Force lookup/create on next upload
            }
        }

        $simpleFields = [
            'schedule_enabled',
            'schedule_frequency',
            'schedule_interval_days',
            'schedule_time',
            'schedule_scope',
            'schedule_include_vendor',
            'schedule_upload_to_drive',
            'keep_local_after_drive_upload',
            'local_retention_count',
            'drive_retention_count',
        ];

        foreach ($simpleFields as $field) {
            if (array_key_exists($field, $validated)) {
                $settings->{$field} = $validated[$field];
            }
        }

        // Sync interval days cleanly for presets
        if ($settings->schedule_frequency === BackupSetting::FREQ_DAILY) {
            $settings->schedule_interval_days = 1;
        } elseif ($settings->schedule_frequency === BackupSetting::FREQ_WEEKLY) {
            $settings->schedule_interval_days = 7;
        } elseif ($settings->schedule_frequency === BackupSetting::FREQ_MONTHLY) {
            $settings->schedule_interval_days = 30;
        }

        if ($settings->schedule_enabled) {
            $settings->next_scheduled_run_at = $settings->calculateNextRunAt(now(), false);
        } else {
            $settings->next_scheduled_run_at = null;
        }

        $settings->save();

        AuditLog::log('backup_settings_updated', 'BackupSetting', $settings->id, null, [
            'schedule_enabled' => $settings->schedule_enabled,
            'schedule_frequency' => $settings->schedule_frequency,
            'schedule_interval_days' => $settings->schedule_interval_days,
            'schedule_upload_to_drive' => $settings->schedule_upload_to_drive,
        ]);

        return response()->json([
            'message' => 'ব্যাকআপ ও শিডিউল সেটিংস সফলভাবে সংরক্ষণ করা হয়েছে!',
            'settings' => $settings->fresh()->toSafeArray(),
        ]);
    }

    /**
     * Get the "Continue with Google" OAuth URL to connect Google Drive.
     */
    public function googleDriveAuthUrl(Request $request): JsonResponse
    {
        try {
            $url = $this->driveService->buildAuthorizationUrl(
                (int) $request->user()->id,
                $request->getSchemeAndHttpHost()
            );

            return response()->json([
                'auth_url' => $url,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Public OAuth 2.0 callback endpoint redirected back from Google Sign-In.
     */
    public function googleDriveCallback(Request $request): RedirectResponse
    {
        if ($request->filled('error')) {
            $err = (string) $request->input('error_description', $request->input('error'));
            return redirect('/admin/settings/backup?gdrive_error=' . urlencode($err));
        }

        $code = (string) $request->input('code', '');
        $state = (string) $request->input('state', '');

        if ($code === '' || $state === '') {
            return redirect('/admin/settings/backup?gdrive_error=' . urlencode('Missing authorization code from Google.'));
        }

        try {
            $this->driveService->handleOAuthCallback($code, $state);
            return redirect('/admin/settings/backup?gdrive=connected');
        } catch (\Throwable $e) {
            return redirect('/admin/settings/backup?gdrive_error=' . urlencode($e->getMessage()));
        }
    }

    /**
     * Test active Google Drive connection.
     */
    public function googleDriveTest(): JsonResponse
    {
        try {
            $info = $this->driveService->testConnection();
            return response()->json([
                'message' => 'Google Drive সংযোগ সক্রিয় আছে!',
                'info' => $info,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Google Drive কানেকশন যাচাই ব্যর্থ হয়েছে: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Disconnect Google Drive account.
     */
    public function googleDriveDisconnect(): JsonResponse
    {
        $settings = BackupSetting::current();
        $this->driveService->disconnect($settings);

        return response()->json([
            'message' => 'Google Drive অ্যাকাউন্ট সংযোগ বিচ্ছিন্ন করা হয়েছে।',
            'settings' => $settings->fresh()->toSafeArray(),
        ]);
    }

    /**
     * Manually trigger the scheduled backup pipeline now (for admin verification).
     */
    public function runScheduledNow(): JsonResponse
    {
        $result = $this->scheduledRunner->run(force: true);
        $settings = BackupSetting::current();

        if (! $result['success']) {
            return response()->json([
                'message' => $result['message'] ?: ($settings->last_scheduled_error ?: 'Scheduled backup run failed.'),
                'settings' => $settings->toSafeArray(),
            ], 500);
        }

        return response()->json([
            'message' => $result['message'] ?: 'শিডিউল ব্যাকআপ সফলভাবে সম্পন্ন হয়েছে!',
            'backup' => $result['backup'],
            'settings' => $settings->toSafeArray(),
        ]);
    }

    /**
     * Secret-token protected HTTP cron endpoint (fallback trigger if server cron uses curl/wget).
     */
    public function runCronWebhook(Request $request): JsonResponse
    {
        $settings = BackupSetting::current();
        $provided = (string) ($request->query('token') ?? $request->header('X-Backup-Cron-Token') ?? '');

        if (empty($settings->cron_secret) || ! hash_equals($settings->cron_secret, $provided)) {
            return response()->json(['message' => 'Unauthorized cron token.'], 403);
        }

        $result = $this->scheduledRunner->run(force: false);

        return response()->json([
            'status' => $result['success'] ? 'ok' : 'error',
            'executed' => $result['executed'],
            'output' => $result['message'],
            'timestamp' => now()->toIso8601String(),
        ], $result['success'] ? 200 : 500);
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = (int) floor(log($bytes, 1024));
        $power = min($power, count($units) - 1);
        return round($bytes / (1024 ** $power), 2) . ' ' . $units[$power];
    }
}
