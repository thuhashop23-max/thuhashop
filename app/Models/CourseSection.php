<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CourseSection extends Model
{
    protected $fillable = [
        'course_id',
        'title',
        'description',
        'sort_order',
    ];

    protected static bool $pivotTableEnsured = false;

    public static function ensurePivotTableExists(): void
    {
        if (self::$pivotTableEnsured) {
            return;
        }
        self::$pivotTableEnsured = true;

        if (! Schema::hasTable('course_sections')) {
            return;
        }

        if (! Schema::hasTable('course_section_course')) {
            Schema::create('course_section_course', function (Blueprint $table) {
                $table->id();
                $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
                $table->foreignId('course_section_id')->constrained('course_sections')->cascadeOnDelete();
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['course_id', 'course_section_id']);
                $table->index(['course_id', 'sort_order']);
            });

            DB::table('course_sections')
                ->orderBy('id')
                ->chunkById(500, function ($rows) {
                    $now = now();
                    $payload = [];
                    foreach ($rows as $row) {
                        $payload[] = [
                            'course_id' => $row->course_id,
                            'course_section_id' => $row->id,
                            'sort_order' => (int) ($row->sort_order ?? 0),
                            'created_at' => $row->created_at ?? $now,
                            'updated_at' => $row->updated_at ?? $now,
                        ];
                    }
                    if (! empty($payload)) {
                        DB::table('course_section_course')->insertOrIgnore($payload);
                    }
                });
        }
    }

    public static function booted(): void
    {
        static::created(function (self $section): void {
            self::ensurePivotTableExists();
            if ($section->course_id && Schema::hasTable('course_section_course')) {
                DB::table('course_section_course')->insertOrIgnore([
                    'course_id' => $section->course_id,
                    'course_section_id' => $section->id,
                    'sort_order' => (int) ($section->sort_order ?? 0),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        static::saved(function (): void {
            Cache::increment('public_courses_cache_version');
        });

        static::deleted(function (): void {
            Cache::increment('public_courses_cache_version');
        });
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function courses(): BelongsToMany
    {
        self::ensurePivotTableExists();

        return $this->belongsToMany(Course::class, 'course_section_course', 'course_section_id', 'course_id')
            ->withPivot('sort_order')
            ->withTimestamps();
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class, 'section_id')->orderBy('sort_order');
    }

    public function allCourseIds(): array
    {
        self::ensurePivotTableExists();

        $ids = DB::table('course_section_course')
            ->where('course_section_id', $this->id)
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($this->course_id && ! in_array((int) $this->course_id, $ids, true)) {
            $ids[] = (int) $this->course_id;
        }

        return array_values(array_unique($ids));
    }
}
