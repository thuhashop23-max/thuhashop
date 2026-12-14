<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BackupSetting extends Model
{
    public const FREQ_DAILY = 'daily';
    public const FREQ_WEEKLY = 'weekly';
    public const FREQ_MONTHLY = 'monthly';
    public const FREQ_CUSTOM_DAYS = 'custom_days';

    protected $fillable = [
        'google_client_id',
        'google_client_secret_encrypted',
        'google_access_token_encrypted',
        'google_refresh_token_encrypted',
        'google_token_expires_at',
        'google_connected',
        'google_account_email',
        'google_account_name',
        'google_account_avatar',
        'google_drive_folder_id',
        'google_drive_folder_name',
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
        'last_scheduled_run_at',
        'last_scheduled_status',
        'last_scheduled_error',
        'next_scheduled_run_at',
        'cron_secret',
    ];

    protected $hidden = [
        'google_client_secret_encrypted',
        'google_access_token_encrypted',
        'google_refresh_token_encrypted',
    ];

    protected $casts = [
        'google_connected' => 'boolean',
        'google_token_expires_at' => 'datetime',
        'schedule_enabled' => 'boolean',
        'schedule_interval_days' => 'integer',
        'schedule_include_vendor' => 'boolean',
        'schedule_upload_to_drive' => 'boolean',
        'keep_local_after_drive_upload' => 'boolean',
        'local_retention_count' => 'integer',
        'drive_retention_count' => 'integer',
        'last_scheduled_run_at' => 'datetime',
        'next_scheduled_run_at' => 'datetime',
    ];

    public static function ensureSchema(): void
    {
        try {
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
                    $table->string('schedule_frequency', 30)->default('daily');
                    $table->unsignedInteger('schedule_interval_days')->default(1);
                    $table->string('schedule_time', 5)->default('02:00');
                    $table->string('schedule_scope', 30)->default('full');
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
        } catch (\Throwable $e) {
            // Ignore in read-only contexts
        }
    }

    public static function current(): self
    {
        static::ensureSchema();
        Backup::ensureSchema();

        $setting = static::first();
        if (! $setting) {
            $setting = static::create([
                'google_drive_folder_name' => 'MonologueEdu Backups',
                'schedule_enabled' => false,
                'schedule_frequency' => self::FREQ_DAILY,
                'schedule_interval_days' => 1,
                'schedule_time' => '02:00',
                'schedule_scope' => Backup::SCOPE_FULL,
                'schedule_include_vendor' => true,
                'schedule_upload_to_drive' => true,
                'keep_local_after_drive_upload' => true,
                'local_retention_count' => 5,
                'drive_retention_count' => 10,
                'cron_secret' => Str::random(40),
            ]);
        }

        if (empty($setting->cron_secret)) {
            $setting->update(['cron_secret' => Str::random(40)]);
        }

        return $setting;
    }

    // --- Encrypted Secret/Token Accessors ---

    public function setGoogleClientSecret(?string $plain): void
    {
        $this->google_client_secret_encrypted = ! empty($plain) ? Crypt::encryptString(trim($plain)) : null;
    }

    public function getGoogleClientSecret(): ?string
    {
        if (! empty($this->google_client_secret_encrypted)) {
            try {
                return Crypt::decryptString($this->google_client_secret_encrypted);
            } catch (\Throwable $e) {
                return null;
            }
        }

        $envSecret = env('GOOGLE_DRIVE_CLIENT_SECRET');
        return ! empty($envSecret) ? trim((string) $envSecret) : null;
    }

    public function getEffectiveGoogleClientId(): ?string
    {
        if (! empty($this->google_client_id)) {
            return trim((string) $this->google_client_id);
        }

        $envId = env('GOOGLE_DRIVE_CLIENT_ID');
        return ! empty($envId) ? trim((string) $envId) : null;
    }

    public function hasGoogleCredentials(): bool
    {
        return ! empty($this->getEffectiveGoogleClientId()) && ! empty($this->getGoogleClientSecret());
    }

    public function setGoogleAccessToken(?string $token): void
    {
        $this->google_access_token_encrypted = ! empty($token) ? Crypt::encryptString($token) : null;
    }

    public function getGoogleAccessToken(): ?string
    {
        if (empty($this->google_access_token_encrypted)) {
            return null;
        }
        try {
            return Crypt::decryptString($this->google_access_token_encrypted);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setGoogleRefreshToken(?string $token): void
    {
        $this->google_refresh_token_encrypted = ! empty($token) ? Crypt::encryptString($token) : null;
    }

    public function getGoogleRefreshToken(): ?string
    {
        if (empty($this->google_refresh_token_encrypted)) {
            return null;
        }
        try {
            return Crypt::decryptString($this->google_refresh_token_encrypted);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Calculate the next scheduled backup timestamp in application timezone (Asia/Dhaka).
     */
    public function calculateNextRunAt(?Carbon $reference = null, bool $afterCompletedRun = false): Carbon
    {
        $tz = config('app.timezone', 'Asia/Dhaka');
        $now = $reference ? $reference->copy()->setTimezone($tz) : Carbon::now($tz);

        $timeParts = explode(':', $this->schedule_time ?: '02:00');
        $hour = max(0, min(23, (int) ($timeParts[0] ?? 2)));
        $minute = max(0, min(59, (int) ($timeParts[1] ?? 0)));

        $candidate = $now->copy()->setTime($hour, $minute, 0);

        $frequency = $this->schedule_frequency ?: self::FREQ_DAILY;
        $intervalDays = max(1, (int) ($this->schedule_interval_days ?: 1));

        if ($afterCompletedRun) {
            return match ($frequency) {
                self::FREQ_WEEKLY => $candidate->addDays(7),
                self::FREQ_MONTHLY => $candidate->addMonthNoOverflow(),
                self::FREQ_CUSTOM_DAYS => $candidate->addDays($intervalDays),
                default => $candidate->addDay(),
            };
        }

        // First scheduling / config update: if today's slot hasn't passed yet, schedule today; otherwise advance by interval
        if ($candidate->gt($now)) {
            return $candidate;
        }

        return match ($frequency) {
            self::FREQ_WEEKLY => $candidate->addDays(7),
            self::FREQ_MONTHLY => $candidate->addMonthNoOverflow(),
            self::FREQ_CUSTOM_DAYS => $candidate->addDays($intervalDays),
            default => $candidate->addDay(),
        };
    }

    public function getScheduleHumanLabel(): string
    {
        return match ($this->schedule_frequency) {
            self::FREQ_DAILY => 'daily',
            self::FREQ_WEEKLY => 'weekly',
            self::FREQ_MONTHLY => 'monthly',
            self::FREQ_CUSTOM_DAYS => 'every_' . max(1, (int) $this->schedule_interval_days) . '_days',
            default => 'daily',
        };
    }

    /**
     * Safe array representation for Admin UI (never exposes raw secrets/tokens).
     */
    public function toSafeArray(): array
    {
        $secret = $this->getGoogleClientSecret();
        $maskedSecret = $secret
            ? (strlen($secret) > 8 ? substr($secret, 0, 4) . str_repeat('•', 12) . substr($secret, -4) : '••••••••')
            : null;

        return [
            'google_client_id' => $this->getEffectiveGoogleClientId() ?? '',
            'has_google_client_secret' => ! empty($secret),
            'google_client_secret_masked' => $maskedSecret,
            'has_google_credentials' => $this->hasGoogleCredentials(),
            'google_connected' => (bool) $this->google_connected,
            'google_account_email' => $this->google_account_email,
            'google_account_name' => $this->google_account_name,
            'google_account_avatar' => $this->google_account_avatar,
            'google_drive_folder_id' => $this->google_drive_folder_id,
            'google_drive_folder_name' => $this->google_drive_folder_name ?: 'MonologueEdu Backups',
            'schedule_enabled' => (bool) $this->schedule_enabled,
            'schedule_frequency' => $this->schedule_frequency ?: self::FREQ_DAILY,
            'schedule_interval_days' => max(1, (int) ($this->schedule_interval_days ?: 1)),
            'schedule_time' => $this->schedule_time ?: '02:00',
            'schedule_scope' => $this->schedule_scope ?: Backup::SCOPE_FULL,
            'schedule_include_vendor' => (bool) $this->schedule_include_vendor,
            'schedule_upload_to_drive' => (bool) $this->schedule_upload_to_drive,
            'keep_local_after_drive_upload' => (bool) $this->keep_local_after_drive_upload,
            'local_retention_count' => max(1, (int) ($this->local_retention_count ?: 5)),
            'drive_retention_count' => max(1, (int) ($this->drive_retention_count ?: 10)),
            'last_scheduled_run_at' => $this->last_scheduled_run_at?->toIso8601String(),
            'last_scheduled_status' => $this->last_scheduled_status,
            'last_scheduled_error' => $this->last_scheduled_error,
            'next_scheduled_run_at' => $this->next_scheduled_run_at?->toIso8601String(),
            'cron_secret' => $this->cron_secret,
        ];
    }
}
