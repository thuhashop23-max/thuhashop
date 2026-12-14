<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class LessonAttachment extends Model
{
    protected static bool $scheduleColumnChecked = false;

    protected $fillable = [
        'lesson_id',
        'file_name',
        'file_type',
        'file_size',
        'file_path',
        'is_private',
        'available_at',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'is_private' => 'boolean',
        'available_at' => 'datetime',
    ];

    public static function ensureScheduleColumnExists(): void
    {
        if (self::$scheduleColumnChecked) {
            return;
        }

        try {
            if (Schema::hasTable('lesson_attachments') && ! Schema::hasColumn('lesson_attachments', 'available_at')) {
                Schema::table('lesson_attachments', function (Blueprint $table) {
                    $table->dateTime('available_at')->nullable()->after('is_private');
                });
            }
            self::$scheduleColumnChecked = true;
        } catch (\Throwable $e) {
            // Silently ignore if table does not exist yet during early bootstrap/migrations
        }
    }

    public static function resetSchemaCache(): void
    {
        self::$scheduleColumnChecked = false;
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /**
     * Resolve effective scheduled release timestamp, checking both the attachment's
     * own available_at column and any scheduled CourseRoutine material linking to this attachment.
     */
    public function effectiveAvailableAt(): ?Carbon
    {
        $availableAt = $this->available_at ? $this->available_at->copy() : null;

        try {
            if (Schema::hasTable('course_routines') && $this->id) {
                $needle = "/learning/attachments/{$this->id}/download";
                $courseId = $this->relationLoaded('lesson')
                    ? $this->lesson?->course_id
                    : $this->lesson()->value('course_id');

                $routineQuery = CourseRoutine::where('type', CourseRoutine::TYPE_MATERIAL)
                    ->whereNotNull('start_time')
                    ->where('link_url', 'like', "%{$needle}%");

                if ($courseId) {
                    $routineQuery->where('course_id', $courseId);
                }

                $latestRoutineStart = $routineQuery->max('start_time');
                if ($latestRoutineStart) {
                    $routineCarbon = Carbon::parse($latestRoutineStart, config('app.timezone'));
                    if (! $availableAt || $routineCarbon->gt($availableAt)) {
                        $availableAt = $routineCarbon;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Fall back to own available_at
        }

        return $availableAt;
    }

    /**
     * Determine whether this study material is currently locked by a future schedule.
     */
    public function isScheduledLocked(): bool
    {
        $availableAt = $this->effectiveAvailableAt();

        return $availableAt !== null && $availableAt->isFuture();
    }

    public function getFormattedSizeAttribute(): string
    {
        $bytes = $this->file_size;
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }
}
