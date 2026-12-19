<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseBundle;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\Order;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BundleToCourseConverter
{
    public static function ensureConvertedColumnExists(): void
    {
        if (Schema::hasTable('course_bundles') && ! Schema::hasColumn('course_bundles', 'converted_course_id')) {
            Schema::table('course_bundles', function (Blueprint $table) {
                $table->unsignedBigInteger('converted_course_id')->nullable()->after('status');
                $table->index('converted_course_id');
            });
        }
    }

    /**
     * Convert all non-trashed bundles into standalone courses (idempotent).
     *
     * @return array<int, array<string, mixed>>
     */
    public function convertAll(): array
    {
        self::ensureConvertedColumnExists();
        CourseSection::ensurePivotTableExists();

        $bundles = CourseBundle::with(['courses'])->orderBy('id')->get();
        $results = [];

        foreach ($bundles as $bundle) {
            $results[] = $this->convert($bundle);
        }

        Cache::increment('public_courses_cache_version');
        Cache::forget('public_categories_with_counts_v1');

        return $results;
    }

    /**
     * Convert a single bundle into a Course, linking all child sections/lessons/materials,
     * exams, instructors, categories, and preserving student enrollments.
     *
     * @return array<string, mixed>
     */
    public function convert(CourseBundle $bundle): array
    {
        self::ensureConvertedColumnExists();
        CourseSection::ensurePivotTableExists();

        $bundle->loadMissing(['courses' => function ($q) {
            $q->orderByPivot('sort_order', 'asc');
        }]);

        return DB::transaction(function () use ($bundle) {
            $childCourses = $bundle->courses;
            $createdNewCourse = false;
            $reusedCourse = false;
            $targetCourse = null;

            // 1. Reuse already converted course if it still exists
            if (! empty($bundle->converted_course_id)) {
                $targetCourse = Course::withTrashed()->find($bundle->converted_course_id);
                if ($targetCourse) {
                    if ($targetCourse->trashed()) {
                        $targetCourse->restore();
                    }
                    $reusedCourse = true;
                }
            }

            // 2. If single child course has identical slug or title, reuse it to avoid duplicates
            if (! $targetCourse && $childCourses->count() === 1) {
                $onlyChild = $childCourses->first();
                if (
                    $onlyChild && (
                        strtolower((string) $onlyChild->slug) === strtolower((string) $bundle->slug) ||
                        mb_strtolower(trim((string) $onlyChild->title)) === mb_strtolower(trim((string) $bundle->title))
                    )
                ) {
                    $targetCourse = $onlyChild;
                    $reusedCourse = true;
                }
            }

            // 3. Otherwise create a new Course for this bundle
            if (! $targetCourse) {
                $slug = $this->makeUniqueCourseSlug($bundle->slug ?: Str::slug($bundle->title) ?: 'bundle-' . $bundle->id);
                $firstChild = $childCourses->first();
                $regularPrice = (float) $bundle->regular_price;
                $salePrice = (float) $bundle->sale_price;
                $hasDiscount = $salePrice >= 0 && $salePrice < $regularPrice;

                $thumbnail = $bundle->thumbnail;
                if (! $thumbnail && $firstChild) {
                    $thumbnail = $firstChild->getRawOriginal('thumbnail');
                }

                $targetCourse = Course::create([
                    'instructor_id' => $firstChild?->instructor_id,
                    'title' => $bundle->title,
                    'slug' => $slug,
                    'short_description' => $bundle->short_description ?: null,
                    'description' => $bundle->description ?: null,
                    'thumbnail' => $thumbnail ?: null,
                    'price' => $regularPrice,
                    'sale_price' => $hasDiscount ? $salePrice : null,
                    'status' => in_array($bundle->status, ['draft', 'published', 'archived'], true)
                        ? $bundle->status
                        : Course::STATUS_PUBLISHED,
                ]);
                $createdNewCourse = true;
            }

            // 4. Transfer all child courses' sections (shared via course_section_course pivot)
            //    This preserves all lectures (lessons) and study materials (lesson_attachments) with zero duplication.
            $attachedSectionIds = DB::table('course_section_course')
                ->where('course_id', $targetCourse->id)
                ->pluck('course_section_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $nextSectionOrder = (int) (DB::table('course_section_course')
                ->where('course_id', $targetCourse->id)
                ->max('sort_order') ?? 0);

            $sectionsLinked = 0;

            foreach ($childCourses as $child) {
                if ((int) $child->id === (int) $targetCourse->id) {
                    continue;
                }

                $childSectionIds = DB::table('course_section_course')
                    ->where('course_id', $child->id)
                    ->orderBy('sort_order')
                    ->orderBy('course_section_id')
                    ->pluck('course_section_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                // Fallback in case any legacy section exists directly on course_sections.course_id
                $ownedSectionIds = DB::table('course_sections')
                    ->where('course_id', $child->id)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $allChildSectionIds = array_values(array_unique(array_merge($childSectionIds, $ownedSectionIds)));

                foreach ($allChildSectionIds as $sectionId) {
                    if (in_array($sectionId, $attachedSectionIds, true)) {
                        continue;
                    }
                    $nextSectionOrder++;
                    DB::table('course_section_course')->insertOrIgnore([
                        'course_id' => $targetCourse->id,
                        'course_section_id' => $sectionId,
                        'sort_order' => $nextSectionOrder,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $attachedSectionIds[] = $sectionId;
                    $sectionsLinked++;
                }

                // Handle any orphan lessons (section_id IS NULL) on this child course
                $orphanLessons = Lesson::where('course_id', $child->id)
                    ->whereNull('section_id')
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get();

                if ($orphanLessons->isNotEmpty()) {
                    $nextSectionOrder++;
                    $orphanSection = CourseSection::create([
                        'course_id' => $child->id,
                        'title' => $child->title,
                        'description' => 'Transferred from bundle child course',
                        'sort_order' => $nextSectionOrder,
                    ]);
                    foreach ($orphanLessons as $ol) {
                        $ol->update(['section_id' => $orphanSection->id]);
                    }
                    DB::table('course_section_course')->insertOrIgnore([
                        'course_id' => $targetCourse->id,
                        'course_section_id' => $orphanSection->id,
                        'sort_order' => $nextSectionOrder,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $attachedSectionIds[] = (int) $orphanSection->id;
                    $sectionsLinked++;
                }
            }

            // 5. Transfer all child courses' exams (course_exams pivot)
            $examsLinked = 0;
            if (Schema::hasTable('course_exams')) {
                $existingExamIds = DB::table('course_exams')
                    ->where('course_id', $targetCourse->id)
                    ->pluck('exam_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $nextExamOrder = (int) (DB::table('course_exams')
                    ->where('course_id', $targetCourse->id)
                    ->max('order') ?? 0);

                foreach ($childCourses as $child) {
                    if ((int) $child->id === (int) $targetCourse->id) {
                        continue;
                    }

                    $childExamIds = DB::table('course_exams')
                        ->where('course_id', $child->id)
                        ->orderBy('order')
                        ->orderBy('id')
                        ->pluck('exam_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    foreach ($childExamIds as $examId) {
                        if (in_array($examId, $existingExamIds, true)) {
                            continue;
                        }
                        $nextExamOrder++;
                        DB::table('course_exams')->insertOrIgnore([
                            'course_id' => $targetCourse->id,
                            'exam_id' => $examId,
                            'order' => $nextExamOrder,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $existingExamIds[] = $examId;
                        $examsLinked++;
                    }
                }
            }

            // 6. Merge instructors and categories from child courses
            $existingInstructorIds = $targetCourse->instructors()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
            $existingCategoryIds = $targetCourse->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->all();

            foreach ($childCourses as $child) {
                if ((int) $child->id === (int) $targetCourse->id) {
                    continue;
                }

                $childInstructors = $child->instructors()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
                if ($child->instructor_id) {
                    $childInstructors[] = (int) $child->instructor_id;
                }
                foreach (array_unique($childInstructors) as $uid) {
                    if (! in_array($uid, $existingInstructorIds, true)) {
                        $targetCourse->instructors()->syncWithoutDetaching([$uid => ['is_primary' => false]]);
                        $existingInstructorIds[] = $uid;
                    }
                }

                $childCategories = $child->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->all();
                foreach ($childCategories as $catId) {
                    if (! in_array($catId, $existingCategoryIds, true)) {
                        $targetCourse->categories()->syncWithoutDetaching([$catId]);
                        $existingCategoryIds[] = $catId;
                    }
                }
            }

            // 7. Transfer/preserve enrollments from paid bundle orders
            $enrollmentsSynced = 0;
            if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'bundle_id')) {
                $paidOrders = Order::where('bundle_id', $bundle->id)
                    ->where('payment_status', Order::PAYMENT_PAID)
                    ->orderBy('id')
                    ->get();

                foreach ($paidOrders as $order) {
                    if (! $order->user_id) {
                        continue;
                    }
                    $existingEnrollment = Enrollment::where('user_id', $order->user_id)
                        ->where('course_id', $targetCourse->id)
                        ->first();

                    if (! $existingEnrollment) {
                        Enrollment::create([
                            'user_id' => $order->user_id,
                            'course_id' => $targetCourse->id,
                            'order_id' => $order->id,
                            'status' => Enrollment::STATUS_ACTIVE,
                            'enrolled_at' => $order->paid_at ?? $order->created_at ?? now(),
                        ]);
                        $enrollmentsSynced++;
                    } elseif ($existingEnrollment->status !== Enrollment::STATUS_ACTIVE) {
                        $existingEnrollment->update(['status' => Enrollment::STATUS_ACTIVE]);
                        $enrollmentsSynced++;
                    }

                    if (! $order->course_id) {
                        $order->update(['course_id' => $targetCourse->id]);
                    }
                }
            }

            // If single-child bundle created a brand new course, also mirror active child enrollments
            if ($createdNewCourse && $childCourses->count() === 1) {
                $onlyChild = $childCourses->first();
                if ($onlyChild && (int) $onlyChild->id !== (int) $targetCourse->id) {
                    $childEnrollments = Enrollment::where('course_id', $onlyChild->id)
                        ->where('status', Enrollment::STATUS_ACTIVE)
                        ->get();

                    foreach ($childEnrollments as $ce) {
                        $exists = Enrollment::where('user_id', $ce->user_id)
                            ->where('course_id', $targetCourse->id)
                            ->exists();

                        if (! $exists) {
                            Enrollment::create([
                                'user_id' => $ce->user_id,
                                'course_id' => $targetCourse->id,
                                'order_id' => $ce->order_id,
                                'status' => Enrollment::STATUS_ACTIVE,
                                'enrolled_at' => $ce->enrolled_at ?? now(),
                            ]);
                            $enrollmentsSynced++;
                        }
                    }
                }
            }

            // 8. Record converted course ID on the bundle (keep bundle row intact for order history)
            $bundle->converted_course_id = $targetCourse->id;
            $bundle->save();

            return [
                'bundle_id' => $bundle->id,
                'bundle_title' => $bundle->title,
                'course_id' => $targetCourse->id,
                'course_title' => $targetCourse->title,
                'course_slug' => $targetCourse->slug,
                'created_new_course' => $createdNewCourse,
                'reused_existing_course' => $reusedCourse,
                'child_courses_count' => $childCourses->count(),
                'sections_linked' => $sectionsLinked,
                'exams_linked' => $examsLinked,
                'enrollments_synced' => $enrollmentsSynced,
            ];
        });
    }

    protected function makeUniqueCourseSlug(string $base): string
    {
        $clean = Str::slug($base) ?: 'course';
        $slug = $clean;
        $counter = 2;

        while (Course::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $clean . '-' . $counter++;
        }

        return $slug;
    }
}
