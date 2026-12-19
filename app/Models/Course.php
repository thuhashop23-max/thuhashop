<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Course extends Model
{
    use SoftDeletes;
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'instructor_id', // legacy support
        'title',
        'slug',
        'short_description',
        'description',
        'features',
        'faqs',
        'thumbnail',
        'price',
        'sale_price',
        'fake_enrollment_count',
        'class_starts_at',
        'action_buttons',
        'enrolled_action_buttons',
        'enable_discount_timer',
        'coupon_code',
        'coupon_discount_text',
        'discount_deadline',
        'how_to_buy_url',
        'is_featured',
        'enable_manual_payment',
        'enable_sslcommerz',
        'status',
    ];

    protected $casts = [
        'price' => 'float',
        'sale_price' => 'float',
        'features' => 'array',
        'faqs' => 'array',
        'fake_enrollment_count' => 'integer',
        'action_buttons' => 'array',
        'enrolled_action_buttons' => 'array',
        'discount_deadline' => 'datetime',
        'is_featured' => 'boolean',
        'enable_discount_timer' => 'boolean',
        'enable_manual_payment' => 'boolean',
        'enable_sslcommerz' => 'boolean',
    ];

    protected $appends = [
        'effective_price',
        'discount_percent',
        'thumbnail_url',
    ];

    protected static bool $faqsColumnEnsured = false;

    public static function ensureFaqsColumnExists(): void
    {
        if (self::$faqsColumnEnsured) {
            return;
        }
        self::$faqsColumnEnsured = true;

        if (Schema::hasTable('courses') && ! Schema::hasColumn('courses', 'faqs')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->json('faqs')->nullable()->after('features');
            });
        }
    }

    public static function booted(): void
    {
        static::saved(function (): void {
            \Illuminate\Support\Facades\Cache::increment('public_courses_cache_version');
            \Illuminate\Support\Facades\Cache::forget('public_categories_with_counts_v1');
        });
        static::deleted(function (): void {
            \Illuminate\Support\Facades\Cache::increment('public_courses_cache_version');
            \Illuminate\Support\Facades\Cache::forget('public_categories_with_counts_v1');
        });

        static::creating(function (self $course): void {
            if (empty($course->slug)) {
                $course->slug = Str::slug($course->title);
            }
        });
    }

    public function instructors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'course_instructors', 'course_id', 'user_id')
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    // Fallback for single instructor relationship
    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    public function getCategoryAttribute(): ?Category
    {
        return $this->relationLoaded('categories') ? $this->categories->first() : $this->categories()->first();
    }

    public function sections(): BelongsToMany
    {
        CourseSection::ensurePivotTableExists();

        return $this->belongsToMany(CourseSection::class, 'course_section_course', 'course_id', 'course_section_id')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('course_section_course.sort_order')
            ->orderBy('course_sections.id');
    }

    public function ownedSections(): HasMany
    {
        return $this->hasMany(CourseSection::class)->orderBy('sort_order');
    }

    public function allLessonIds(): array
    {
        CourseSection::ensurePivotTableExists();

        $sectionIds = \Illuminate\Support\Facades\DB::table('course_section_course')
            ->where('course_id', $this->id)
            ->pluck('course_section_id')
            ->all();

        return Lesson::where(function ($q) use ($sectionIds) {
            $q->where('course_id', $this->id);
            if (! empty($sectionIds)) {
                $q->orWhereIn('section_id', $sectionIds);
            }
        })->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class)->orderBy('sort_order');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function exams(): BelongsToMany
    {
        return $this->belongsToMany(Exam::class, 'course_exams')->withPivot('order')->withTimestamps()->orderBy('course_exams.order');
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'enrollments')
            ->withPivot(['id', 'status', 'enrolled_at'])
            ->withTimestamps();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function nexpilot(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(NexPilot::class);
    }

    public function liveClasses(): HasMany
    {
        return $this->hasMany(LiveClass::class)->orderBy('start_time', 'desc');
    }

    public function routines(): HasMany
    {
        return $this->hasMany(CourseRoutine::class)->orderBy('start_time', 'asc');
    }

    public function scopePublished($query)
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true)->published();
    }

    public function scopeFree($query)
    {
        return $query->where('price', 0)->published();
    }

    public function scopePaid($query)
    {
        return $query->where('price', '>', 0)->published();
    }

    public function getThumbnailAttribute($value): ?string
    {
        if (!$value) {
            return null;
        }
        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://') || str_starts_with($value, 'data:')) {
            return $value;
        }
        return str_starts_with($value, '/') ? $value : '/' . $value;
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        return $this->thumbnail;
    }

    public function getEffectivePriceAttribute(): float
    {
        if ($this->sale_price !== null && $this->sale_price >= 0 && $this->sale_price < $this->price) {
            return (float) $this->sale_price;
        }

        return (float) $this->price;
    }

    public function getDiscountPercentAttribute(): int
    {
        if (! $this->price || $this->sale_price === null || $this->price <= $this->sale_price) {
            return 0;
        }

        return (int) round((($this->price - $this->sale_price) / $this->price) * 100);
    }

    public function isAssignedTeacher(int $userId): bool
    {
        return $this->instructors()->where('users.id', $userId)->exists()
            || $this->instructor_id === $userId;
    }

    public function affiliateSetting(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(CourseAffiliateSetting::class);
    }

    public function bundles(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(CourseBundle::class, 'bundle_courses', 'course_id', 'bundle_id')
            ->withPivot('sort_order')
            ->withTimestamps();
    }
}
