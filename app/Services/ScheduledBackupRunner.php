<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\BackupSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ScheduledBackupRunner
{
    public function __construct(
        protected WebsiteBackupService $backupService,
        protected GoogleDriveBackupService $driveService
    ) {}

    /**
     * Execute the scheduled backup workflow (used by CLI cron, HTTP webhook, and Admin "Run Now" button).
     *
     * @return array{executed: bool, success: bool, message: string, backup: ?Backup}
     */
    public function run(bool $force = false): array
    {
        $settings = BackupSetting::current();

        if (! $force) {
            if (! $settings->schedule_enabled) {
                return [
                    'executed' => false,
                    'success' => true,
                    'message' => 'Scheduled backups are currently disabled.',
                    'backup' => null,
                ];
            }

            if ($settings->next_scheduled_run_at && now()->lt($settings->next_scheduled_run_at)) {
                return [
                    'executed' => false,
                    'success' => true,
                    'message' => 'Next scheduled backup is not due until ' . $settings->next_scheduled_run_at->toDateTimeString(),
                    'backup' => null,
                ];
            }
        }

        try {
            $scope = $settings->schedule_scope ?: Backup::SCOPE_FULL;
            $includeVendor = (bool) $settings->schedule_include_vendor;
            $scheduleLabel = $settings->getScheduleHumanLabel();

            $backup = $this->backupService->createBackup(
                scope: $scope,
                includeVendor: $includeVendor,
                triggerType: Backup::TRIGGER_SCHEDULED,
                scheduleLabel: $scheduleLabel,
                createdBy: null,
                note: 'Automated Scheduled Backup (' . ucfirst(str_replace('_', ' ', $scheduleLabel)) . ')'
            );

            $driveMessage = 'Local backup created.';
            if ($settings->schedule_upload_to_drive && $settings->google_connected) {
                $backup = $this->driveService->uploadBackup($backup, $settings);
                $driveMessage = 'Uploaded to Google Drive (' . ($backup->google_drive_file_id ?: 'OK') . ').';

                if (! $settings->keep_local_after_drive_upload) {
                    $this->backupService->deleteLocalFile($backup);
                }

                $this->driveService->enforceDriveRetention($settings);
            }

            $this->backupService->enforceLocalRetention((int) ($settings->local_retention_count ?: 5));

            $nextRunAt = $settings->schedule_enabled
                ? $settings->calculateNextRunAt(now(), true)
                : null;

            $settings->update([
                'last_scheduled_run_at' => now(),
                'last_scheduled_status' => 'success',
                'last_scheduled_error' => null,
                'next_scheduled_run_at' => $nextRunAt,
            ]);

            return [
                'executed' => true,
                'success' => true,
                'message' => "Scheduled backup completed: {$backup->filename} ({$backup->formatted_size}). {$driveMessage}",
                'backup' => $backup->fresh(),
            ];
        } catch (\Throwable $e) {
            Log::error('Scheduled backup failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            $nextRunAt = $settings->schedule_enabled
                ? $settings->calculateNextRunAt(now(), true)
                : null;

            $settings->update([
                'last_scheduled_run_at' => now(),
                'last_scheduled_status' => 'failed',
                'last_scheduled_error' => Str::limit($e->getMessage(), 1000),
                'next_scheduled_run_at' => $nextRunAt,
            ]);

            return [
                'executed' => true,
                'success' => false,
                'message' => 'Scheduled backup failed: ' . $e->getMessage(),
                'backup' => null,
            ];
        }
    }
}
