<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('backups')) {
            Schema::create('backups', function (Blueprint $table) {
                $table->id();
                $table->string('filename')->unique();
                $table->string('disk_path')->nullable();
                $table->string('scope', 30)->default('full'); // full, database, files
                $table->string('trigger_type', 20)->default('manual'); // manual, scheduled
                $table->string('schedule_label', 50)->nullable();
                $table->boolean('include_vendor')->default(true);
                $table->string('note', 255)->nullable();
                $table->unsignedBigInteger('size_bytes')->default(0);
                $table->unsignedInteger('files_count')->default(0);
                $table->unsignedInteger('tables_count')->default(0);
                $table->string('checksum_sha256', 64)->nullable();
                $table->string('status', 20)->default('running'); // running, completed, failed
                $table->text('error_message')->nullable();
                $table->boolean('local_exists')->default(false);
                $table->boolean('google_drive_uploaded')->default(false);
                $table->string('google_drive_file_id')->nullable();
                $table->string('google_drive_file_url', 500)->nullable();
                $table->text('google_drive_error')->nullable();
                $table->timestamp('google_drive_uploaded_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index(['trigger_type', 'created_at']);
            });
        }

        if (! Schema::hasTable('backup_settings')) {
            Schema::create('backup_settings', function (Blueprint $table) {
                $table->id();
                $table->text('google_client_id')->nullable();
                $table->text('google_client_secret_encrypted')->nullable();
                $table->text('google_access_token_encrypted')->nullable();
                $table->text('google_refresh_token_encrypted')->nullable();
                $table->timestamp('google_token_expires_at')->nullable();
                $table->boolean('google_connected')->default(false);
                $table->string('google_account_email')->nullable();
                $table->string('google_account_name')->nullable();
                $table->string('google_account_avatar', 500)->nullable();
                $table->string('google_drive_folder_id')->nullable();
                $table->string('google_drive_folder_name')->default('MonologueEdu Backups');

                $table->boolean('schedule_enabled')->default(false);
                $table->string('schedule_frequency', 30)->default('daily'); // daily, weekly, monthly, custom_days
                $table->unsignedInteger('schedule_interval_days')->default(1);
                $table->string('schedule_time', 5)->default('02:00');
                $table->string('schedule_scope', 30)->default('full'); // full, database, files
                $table->boolean('schedule_include_vendor')->default(true);
                $table->boolean('schedule_upload_to_drive')->default(true);
                $table->boolean('keep_local_after_drive_upload')->default(true);
                $table->unsignedInteger('local_retention_count')->default(5);
                $table->unsignedInteger('drive_retention_count')->default(10);

                $table->timestamp('last_scheduled_run_at')->nullable();
                $table->string('last_scheduled_status', 30)->nullable();
                $table->text('last_scheduled_error')->nullable();
                $table->timestamp('next_scheduled_run_at')->nullable();
                $table->string('cron_secret', 64)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('backups');
        Schema::dropIfExists('backup_settings');
    }
};
