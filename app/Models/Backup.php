<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class Backup extends Model
{
    public const SCOPE_FULL = 'full';
    public const SCOPE_DATABASE = 'database';
    public const SCOPE_FILES = 'files';

    public const TRIGGER_MANUAL = 'manual';
    public const TRIGGER_SCHEDULED = 'scheduled';

    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'filename',
        'disk_path',
        'scope',
        'trigger_type',
        'schedule_label',
        'include_vendor',
        'note',
        'size_bytes',
        'files_count',
        'tables_count',
        'checksum_sha256',
        'status',
        'error_message',
        'local_exists',
        'google_drive_uploaded',
        'google_drive_file_id',
        'google_drive_file_url',
        'google_drive_error',
        'google_drive_uploaded_at',
        'created_by',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'include_vendor' => 'boolean',
        'size_bytes' => 'integer',
        'files_count' => 'integer',
        'tables_count' => 'integer',
        'local_exists' => 'boolean',
        'google_drive_uploaded' => 'boolean',
        'google_drive_uploaded_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected $appends = ['formatted_size'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getFormattedSizeAttribute(): string
    {
        $bytes = (int) ($this->size_bytes ?? 0);
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = (int) floor(log($bytes, 1024));
        $power = min($power, count($units) - 1);
        return round($bytes / (1024 ** $power), 2) . ' ' . $units[$power];
    }

    public function absoluteFilePath(): ?string
    {
        if (empty($this->disk_path)) {
            return null;
        }
        return storage_path('app/' . ltrim($this->disk_path, '/\\'));
    }

    public function hasLocalFileOnDisk(): bool
    {
        $path = $this->absoluteFilePath();
        return $path !== null && is_file($path);
    }

    public static function ensureSchema(): void
    {
        try {
            if (! Schema::hasTable('backups')) {
                Schema::create('backups', function (Blueprint $table) {
                    $table->id();
                    $table->string('filename')->unique();
                    $table->string('disk_path')->nullable();
                    $table->string('scope', 30)->default('full');
                    $table->string('trigger_type', 20)->default('manual');
                    $table->string('schedule_label', 50)->nullable();
                    $table->boolean('include_vendor')->default(true);
                    $table->string('note', 255)->nullable();
                    $table->unsignedBigInteger('size_bytes')->default(0);
                    $table->unsignedInteger('files_count')->default(0);
                    $table->unsignedInteger('tables_count')->default(0);
                    $table->string('checksum_sha256', 64)->nullable();
                    $table->string('status', 20)->default('running');
                    $table->text('error_message')->nullable();
                    $table->boolean('local_exists')->default(false);
                    $table->boolean('google_drive_uploaded')->default(false);
                    $table->string('google_drive_file_id')->nullable();
                    $table->string('google_drive_file_url', 500)->nullable();
                    $table->text('google_drive_error')->nullable();
                    $table->timestamp('google_drive_uploaded_at')->nullable();
                    $table->unsignedBigInteger('created_by')->nullable();
                    $table->timestamp('started_at')->nullable();
                    $table->timestamp('completed_at')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Ignore in read-only contexts
        }
    }
}
