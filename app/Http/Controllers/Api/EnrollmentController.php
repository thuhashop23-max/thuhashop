<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use App\Models\LessonProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnrollmentController extends Controller
{
    public function enrollFree(Course $course): JsonResponse
    {
        $user = auth()->user();

        if ($course->status !== Course::STATUS_PUBLISHED) {
            abort(404, 'কোর্সটি সক্রিয় নেই।');
        }

        if ($course->price > 0) {
            return response()->json([
                'message' => 'এটি একটি পেইড কোর্স। এনরোল করার জন্য চেকআউট সম্পন্ন করুন।',
            ], 422);
        }

        if ($user->isEnrolledIn($course->id)) {
            $enrollment = Enrollment::where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->first();

            $pilot = $course->nexpilot;
            if ($enrollment && $pilot && $pilot->is_active && (float)$pilot->price <= 0 && !$enrollment->has_nexpilot) {
                $enrollment->update([
                    'has_nexpilot' => true,
                    'nexpilot_id' => $pilot->id,
                ]);
            }

            return response()->json([
                'message' => 'আপনি ইতিমধ্যে এই কোর্সে এনরোল করেছেন।',
                'enrollment' => $enrollment,
            ]);
        }

        $pilot = $course->nexpilot;
        $hasPilot = (bool) ($pilot && $pilot->is_active && (float)$pilot->price <= 0);

        $enrollment = Enrollment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'has_nexpilot' => $hasPilot,
            'nexpilot_id' => $hasPilot ? $pilot->id : null,
            'enrolled_at' => now(),
        ]);

        return response()->json([
            'message' => 'অভিনন্দন! ফ্রি কোর্সে সফলভাবে এনরোল সম্পন্ন হয়েছে।',
            'enrollment' => $enrollment,
        ], 201);
    }

    public function myCourses(Request $request): JsonResponse
    {
        $user = $request->user();

        $enrollments = $user->enrollments()
            ->with(['course' => function ($q) {
                $q->with(['instructors:id,name', 'instructor:id,name', 'nexpilot:id,course_id,title,price,is_active'])
                  ->withCount('lessons');
            }])
            ->where('status', Enrollment::STATUS_ACTIVE)
            ->latest('enrolled_at')
            ->get();

        $courseIds = $enrollments->pluck('course_id')->filter()->unique()->values()->all();

        // Bulk preload lesson memberships (direct + shared sections), completed counts, last accessed, and first lessons
        $lessonIdsByCourse = [];
        $completedByCourse = [];
        $lastAccessedByCourse = [];
        $firstLessonByCourse = [];
        if (! empty($courseIds)) {
            CourseSection::ensurePivotTableExists();

            $sectionRows = DB::table('course_section_course')
                ->whereIn('course_id', $courseIds)
                ->orderBy('sort_order')
                ->orderBy('course_section_id')
                ->get(['course_id', 'course_section_id']);

            $allSectionIds = $sectionRows->pluck('course_section_id')->unique()->values()->all();
            $lessonsBySection = ! empty($allSectionIds)
                ? Lesson::whereIn('section_id', $allSectionIds)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'section_id'])
                    ->groupBy('section_id')
                : collect();

            foreach ($courseIds as $cid) {
                $lessonIdsByCourse[$cid] = [];
            }

            foreach ($sectionRows as $sr) {
                $cid = (int) $sr->course_id;
                foreach ($lessonsBySection->get($sr->course_section_id, collect()) as $lRow) {
                    $lid = (int) $lRow->id;
                    $lessonIdsByCourse[$cid][$lid] = $lid;
                    if (! isset($firstLessonByCourse[$cid])) {
                        $firstLessonByCourse[$cid] = $lid;
                    }
                }
            }

            foreach (
                Lesson::whereIn('course_id', $courseIds)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'course_id']) as $fl
            ) {
                $cid = (int) $fl->course_id;
                $lid = (int) $fl->id;
                $lessonIdsByCourse[$cid][$lid] = $lid;
                if (! isset($firstLessonByCourse[$cid])) {
                    $firstLessonByCourse[$cid] = $lid;
                }
            }

            $allRelevantLessonIds = collect($lessonIdsByCourse)
                ->flatMap(fn ($map) => array_values($map))
                ->unique()
                ->values()
                ->all();

            $completedLessonSet = ! empty($allRelevantLessonIds)
                ? LessonProgress::where('user_id', $user->id)
                    ->where('is_completed', true)
                    ->where(function ($q) use ($courseIds, $allRelevantLessonIds) {
                        $q->whereIn('course_id', $courseIds)
                            ->orWhereIn('lesson_id', $allRelevantLessonIds);
                    })
                    ->pluck('lesson_id')
                    ->map(fn ($id) => (int) $id)
                    ->flip()
                    ->all()
                : [];

            foreach ($lessonIdsByCourse as $cid => $lMap) {
                $cnt = 0;
                foreach ($lMap as $lid) {
                    if (isset($completedLessonSet[$lid])) {
                        $cnt++;
                    }
                }
                $completedByCourse[$cid] = $cnt;
            }

            foreach (
                LessonProgress::where('user_id', $user->id)
                    ->whereIn('course_id', $courseIds)
                    ->orderByDesc('last_accessed_at')
                    ->get(['course_id', 'lesson_id']) as $lp
            ) {
                if (! isset($lastAccessedByCourse[$lp->course_id])) {
                    $lastAccessedByCourse[$lp->course_id] = $lp->lesson_id;
                }
            }
        }

        $coursesData = $enrollments->filter(fn ($e) => $e->course !== null)->map(function ($enrollment) use ($user, $lessonIdsByCourse, $completedByCourse, $lastAccessedByCourse, $firstLessonByCourse) {
            $course = $enrollment->course;
            $totalLessons = isset($lessonIdsByCourse[$course->id])
                ? count($lessonIdsByCourse[$course->id])
                : (int) $course->lessons_count;

            $completedCount = (int) ($completedByCourse[$course->id] ?? 0);
            $percentage = $totalLessons > 0 ? (int) round(($completedCount / $totalLessons) * 100) : 0;
            $lastLessonId = $lastAccessedByCourse[$course->id] ?? ($firstLessonByCourse[$course->id] ?? null);

            $pilot = $course->nexpilot;
            $hasActivePilot = (bool) ($pilot && $pilot->is_active);
            $pilotPrice = $pilot ? (float) $pilot->price : 0;
            $hasPilotAccess = (bool) (
                $user->isAdmin() ||
                $user->isTeacher() ||
                ($hasActivePilot && ($pilotPrice <= 0 || $enrollment->has_nexpilot))
            );

            return [
                'course' => $course,
                'access_key' => $enrollment->getOrGenerateAccessKey(),
                'enrolled_at' => $enrollment->enrolled_at,
                'total_lessons' => $totalLessons,
                'completed_lessons' => $completedCount,
                'progress_percentage' => $percentage,
                'last_lesson_id' => $lastLessonId,
                'has_nexpilot' => $hasPilotAccess,
                'nexpilot_id' => $pilot ? $pilot->id : null,
                'has_active_pilot' => $hasActivePilot,
                'pilot_price' => $pilotPrice,
                'pilot_title' => $pilot ? $pilot->title : null,
            ];
        })->values();

        return response()->json($coursesData);
    }

    public function getLesson(Course $course, Lesson $lesson): JsonResponse
    {
        $user = auth()->user();

        if (! $lesson->isAccessibleInCourse($course)) {
            abort(404, 'এই ক্লাসটি উক্ত কোর্সের অন্তর্ভুক্ত নয়।');
        }

        // Authorization check
        $canAccess = false;
        if ($user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard())) {
            $canAccess = true;
        } elseif ($user->isTeacher() && $course->isAssignedTeacher($user->id)) {
            $canAccess = true;
        } elseif ($lesson->is_preview) {
            $canAccess = true;
        } elseif ($user->isEnrolledIn($course->id)) {
            $canAccess = true;
        }

        if (! $canAccess) {
            abort(403, 'এই ক্লাসে প্রবেশ করার জন্য আপনাকে কোর্সে এনরোল হতে হবে।');
        }

        // Track last accessed
        if ($user->isEnrolledIn($course->id)) {
            LessonProgress::updateOrCreate(
                ['user_id' => $user->id, 'lesson_id' => $lesson->id],
                ['course_id' => $course->id, 'last_accessed_at' => now()]
            );
        }

        // Fetch curriculum structure for sidebar with completion markers
        $sections = $course->sections()
            ->with(['lessons' => function ($q) {
                $q->select('id', 'course_id', 'section_id', 'title', 'slug', 'duration_minutes', 'is_preview', 'sort_order')
                  ->orderBy('sort_order');
            }])
            ->orderBy('sort_order')
            ->get();

        $courseLessonIds = $course->allLessonIds();
        $completedLessonIds = LessonProgress::where('user_id', $user->id)
            ->where('is_completed', true)
            ->where(function ($q) use ($course, $courseLessonIds) {
                $q->where('course_id', $course->id);
                if (! empty($courseLessonIds)) {
                    $q->orWhereIn('lesson_id', $courseLessonIds);
                }
            })
            ->pluck('lesson_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        LessonAttachment::ensureScheduleColumnExists();

        $isAdminOrTeacher = $user->isAdmin()
            || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard())
            || ($user->isTeacher() && $course->isAssignedTeacher($user->id));

        $lesson->load(['attachments', 'section']);

        $formattedAttachments = $lesson->attachments->map(function (LessonAttachment $att) use ($isAdminOrTeacher) {
            $effectiveAvailableAt = $att->effectiveAvailableAt();
            $isScheduledFuture = $effectiveAvailableAt !== null && $effectiveAvailableAt->isFuture();
            $isLockedForUser = $isScheduledFuture && ! $isAdminOrTeacher;

            $data = $att->toArray();
            $data['formatted_size'] = $att->formatted_size;
            $data['available_at'] = $effectiveAvailableAt ? $effectiveAvailableAt->toISOString() : null;
            $data['is_locked'] = $isLockedForUser;
            $data['is_scheduled'] = $isScheduledFuture;

            // Never leak external link URLs or file paths before the scheduled release time
            if ($isLockedForUser) {
                $data['file_path'] = null;
            }

            return $data;
        })->values();

        $lessonPayload = $lesson->toArray();
        $lessonPayload['attachments'] = $formattedAttachments;

        return response()->json([
            'lesson' => $lessonPayload,
            'sections' => $sections,
            'completed_lesson_ids' => $completedLessonIds,
            'is_completed' => in_array($lesson->id, $completedLessonIds, true),
            'server_now' => now()->toISOString(),
        ]);
    }

    public function toggleProgress(Request $request, Lesson $lesson): JsonResponse
    {
        $user = $request->user();
        $requestedCourseId = $request->integer('course_id', 0);
        $targetCourse = $requestedCourseId > 0 ? Course::find($requestedCourseId) : null;
        if (! $targetCourse || ! $lesson->isAccessibleInCourse($targetCourse)) {
            $targetCourse = $lesson->course;
        }

        $progress = LessonProgress::firstOrNew([
            'user_id' => $user->id,
            'lesson_id' => $lesson->id,
        ]);

        $progress->course_id = $targetCourse ? $targetCourse->id : $lesson->course_id;
        $progress->is_completed = ! $progress->is_completed;
        $progress->completed_at = $progress->is_completed ? now() : null;
        $progress->last_accessed_at = now();
        $progress->save();

        $courseLessonIds = $targetCourse ? $targetCourse->allLessonIds() : [$lesson->id];
        $totalLessons = count($courseLessonIds);
        $completedLessons = ! empty($courseLessonIds)
            ? LessonProgress::where('user_id', $user->id)
                ->where('is_completed', true)
                ->where(function ($q) use ($targetCourse, $courseLessonIds) {
                    if ($targetCourse) {
                        $q->where('course_id', $targetCourse->id)
                            ->orWhereIn('lesson_id', $courseLessonIds);
                    } else {
                        $q->whereIn('lesson_id', $courseLessonIds);
                    }
                })
                ->distinct('lesson_id')
                ->count('lesson_id')
            : 0;

        $percentage = $totalLessons > 0 ? (int) round(($completedLessons / $totalLessons) * 100) : 0;

        return response()->json([
            'is_completed' => $progress->is_completed,
            'completed_lessons' => $completedLessons,
            'total_lessons' => $totalLessons,
            'progress_percentage' => $percentage,
        ]);
    }
}
