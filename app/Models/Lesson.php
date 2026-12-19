<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Lesson extends Model
{
    protected $fillable = [
        'course_id',
        'section_id',
        'title',
        'slug',
        'content',
        'video_url',
        'duration_minutes',
        'is_preview',
        'status',
        'sort_order',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'is_preview' => 'boolean',
        'sort_order' => 'integer',
    ];

    public static function booted(): void
    {
        static::creating(function (self $lesson): void {
            if (empty($lesson->slug)) {
                $lesson->slug = Str::slug($lesson->title);
            }
        });
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(CourseSection::class, 'section_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(LessonAttachment::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(LessonComment::class)->whereNull('parent_id')->with('replies.user', 'user')->latest();
    }

    public function allComments(): HasMany
    {
        return $this->hasMany(LessonComment::class);
    }

    public function progress(): HasMany
    {
        return $this->hasMany(LessonProgress::class);
    }

    public function allCourseIds(): array
    {
        CourseSection::ensurePivotTableExists();

        $ids = [];
        if ($this->course_id) {
            $ids[] = (int) $this->course_id;
        }
        if ($this->section_id) {
            $linkedIds = \Illuminate\Support\Facades\DB::table('course_section_course')
                ->where('course_section_id', $this->section_id)
                ->pluck('course_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $ids = array_merge($ids, $linkedIds);
        }

        return array_values(array_unique($ids));
    }

    public function isAccessibleInCourse(Course $course): bool
    {
        if ((int) $this->course_id === (int) $course->id) {
            return true;
        }

        if (! $this->section_id) {
            return false;
        }

        CourseSection::ensurePivotTableExists();

        return \Illuminate\Support\Facades\DB::table('course_section_course')
            ->where('course_id', $course->id)
            ->where('course_section_id', $this->section_id)
            ->exists();
    }
}
