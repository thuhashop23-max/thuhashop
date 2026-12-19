<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Exam;
use App\Models\ExamSetting;
use App\Models\Lesson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CourseBuilderController extends Controller
{
    protected function authorizeCourseAccess(Course $course): void
    {
        $user = auth()->user();
        $isAdmin = $user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard());
        if (! $isAdmin && ! $course->isAssignedTeacher($user->id)) {
            abort(403, 'এই কোর্সের কারিকুলাম পরিচালনার অনুমতি আপনার নেই।');
        }
    }

    protected function authorizeSectionAccess(CourseSection $section, ?Course $contextCourse = null): void
    {
        $user = auth()->user();
        $isAdmin = $user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard());
        if ($isAdmin) {
            return;
        }

        if ($contextCourse && $contextCourse->isAssignedTeacher($user->id)) {
            return;
        }

        $courseIds = $section->allCourseIds();
        $hasAccess = ! empty($courseIds) && Course::whereIn('id', $courseIds)
            ->get()
            ->contains(fn (Course $c) => $c->isAssignedTeacher($user->id));

        if (! $hasAccess) {
            abort(403, 'এই সেকশন পরিচালনার অনুমতি আপনার নেই।');
        }
    }

    protected function authorizeLessonAccess(Lesson $lesson): void
    {
        $user = auth()->user();
        $isAdmin = $user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard());
        if ($isAdmin) {
            return;
        }

        $courseIds = $lesson->allCourseIds();
        $hasAccess = ! empty($courseIds) && Course::whereIn('id', $courseIds)
            ->get()
            ->contains(fn (Course $c) => $c->isAssignedTeacher($user->id));

        if (! $hasAccess) {
            abort(403, 'এই লেসন পরিচালনার অনুমতি আপনার নেই।');
        }
    }

    public function searchCourses(Request $request): JsonResponse
    {
        $user = auth()->user();
        $isAdmin = $user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard());
        $q = trim((string) $request->input('q', ''));
        $excludeCourseId = $request->integer('exclude_course_id', 0);

        $query = Course::query()
            ->select(['id', 'title', 'slug', 'status', 'thumbnail'])
            ->when(! $isAdmin, function ($builder) use ($user) {
                $builder->where(function ($sub) use ($user) {
                    $sub->where('instructor_id', $user->id)
                        ->orWhereHas('instructors', fn ($iq) => $iq->where('users.id', $user->id));
                });
            })
            ->when($excludeCourseId > 0, fn ($builder) => $builder->where('id', '!=', $excludeCourseId))
            ->when($q !== '', function ($builder) use ($q) {
                $builder->where(function ($sub) use ($q) {
                    $sub->where('title', 'like', "%{$q}%")
                        ->orWhere('slug', 'like', "%{$q}%")
                        ->orWhere('short_description', 'like', "%{$q}%");
                });
            })
            ->orderByDesc('id')
            ->limit(25);

        return response()->json([
            'courses' => $query->get(),
        ]);
    }

    public function getCurriculum(Course $course): JsonResponse
    {
        $this->authorizeCourseAccess($course);

        $sections = $course->sections()
            ->with(['lessons.attachments', 'courses:id,title,slug,status'])
            ->get()
            ->map(function (CourseSection $sec) {
                if ($sec->pivot && isset($sec->pivot->sort_order)) {
                    $sec->sort_order = (int) $sec->pivot->sort_order;
                }
                return $sec;
            });

        return response()->json([
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'status' => $course->status,
                'price' => $course->price,
                'sale_price' => $course->sale_price,
            ],
            'sections' => $sections,
        ]);
    }

    public function storeSection(Request $request, Course $course): JsonResponse
    {
        $this->authorizeCourseAccess($course);
        CourseSection::ensurePivotTableExists();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['integer', 'exists:courses,id'],
        ]);

        $extraCourseIds = collect($validated['course_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && $id !== (int) $course->id)
            ->unique()
            ->values();

        if ($extraCourseIds->isNotEmpty()) {
            Course::whereIn('id', $extraCourseIds)->get()->each(function (Course $target) {
                $this->authorizeCourseAccess($target);
            });
        }

        $maxSort = (int) ($course->sections()->max('course_section_course.sort_order') ?? 0);

        $section = CourseSection::create([
            'course_id' => $course->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'sort_order' => $maxSort + 1,
        ]);

        // Ensure primary course link uses the computed sort order
        DB::table('course_section_course')->updateOrInsert(
            ['course_id' => $course->id, 'course_section_id' => $section->id],
            ['sort_order' => $maxSort + 1, 'created_at' => now(), 'updated_at' => now()]
        );

        foreach ($extraCourseIds as $targetId) {
            $targetMax = (int) (DB::table('course_section_course')
                ->where('course_id', $targetId)
                ->max('sort_order') ?? 0);

            DB::table('course_section_course')->updateOrInsert(
                ['course_id' => $targetId, 'course_section_id' => $section->id],
                ['sort_order' => $targetMax + 1, 'created_at' => now(), 'updated_at' => now()]
            );
        }

        Cache::increment('public_courses_cache_version');

        return response()->json([
            'message' => $extraCourseIds->isNotEmpty()
                ? 'নতুন সেকশন তৈরি করে নির্বাচিত কোর্সগুলোতেও যুক্ত করা হয়েছে।'
                : 'নতুন সেকশন যুক্ত করা হয়েছে।',
            'section' => $section->load(['lessons.attachments', 'courses:id,title,slug,status']),
        ], 201);
    }

    public function updateSection(Request $request, CourseSection $section): JsonResponse
    {
        CourseSection::ensurePivotTableExists();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['integer', 'exists:courses,id'],
            'context_course_id' => ['nullable', 'integer', 'exists:courses,id'],
        ]);

        $contextCourse = ! empty($validated['context_course_id'])
            ? Course::find($validated['context_course_id'])
            : null;

        $this->authorizeSectionAccess($section, $contextCourse);

        $section->update([
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
        ]);

        if ($request->has('course_ids')) {
            $selectedIds = collect($validated['course_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();

            $anchorId = $contextCourse ? (int) $contextCourse->id : (int) $section->course_id;
            if ($anchorId > 0 && ! $selectedIds->contains($anchorId)) {
                $selectedIds->prepend($anchorId);
            }

            if ($selectedIds->isNotEmpty()) {
                Course::whereIn('id', $selectedIds)->get()->each(function (Course $target) {
                    $this->authorizeCourseAccess($target);
                });

                $existingRows = DB::table('course_section_course')
                    ->where('course_section_id', $section->id)
                    ->pluck('sort_order', 'course_id');

                // Detach courses no longer selected
                DB::table('course_section_course')
                    ->where('course_section_id', $section->id)
                    ->whereNotIn('course_id', $selectedIds->all())
                    ->delete();

                foreach ($selectedIds as $targetId) {
                    if ($existingRows->has($targetId)) {
                        continue;
                    }
                    $targetMax = (int) (DB::table('course_section_course')
                        ->where('course_id', $targetId)
                        ->max('sort_order') ?? 0);
                    DB::table('course_section_course')->insertOrIgnore([
                        'course_id' => $targetId,
                        'course_section_id' => $section->id,
                        'sort_order' => $targetMax + 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                if (! $selectedIds->contains((int) $section->course_id)) {
                    $section->update(['course_id' => $selectedIds->first()]);
                }
            }
        }

        Cache::increment('public_courses_cache_version');

        return response()->json([
            'message' => 'সেকশন আপডেট করা হয়েছে।',
            'section' => $section->fresh(['lessons.attachments', 'courses:id,title,slug,status']),
        ]);
    }

    public function deleteSection(Request $request, CourseSection $section): JsonResponse
    {
        CourseSection::ensurePivotTableExists();

        $contextCourseId = $request->integer('course_id', 0);
        $contextCourse = $contextCourseId > 0 ? Course::find($contextCourseId) : null;
        $this->authorizeSectionAccess($section, $contextCourse);

        $linkedIds = $section->allCourseIds();
        if ($contextCourseId > 0 && count($linkedIds) > 1 && in_array($contextCourseId, $linkedIds, true)) {
            DB::table('course_section_course')
                ->where('course_section_id', $section->id)
                ->where('course_id', $contextCourseId)
                ->delete();

            if ((int) $section->course_id === $contextCourseId) {
                $remainingId = collect($linkedIds)->first(fn ($id) => $id !== $contextCourseId);
                if ($remainingId) {
                    $section->update(['course_id' => $remainingId]);
                }
            }

            Cache::increment('public_courses_cache_version');

            return response()->json([
                'detached' => true,
                'message' => 'এই কোর্স থেকে শেয়ার্ড সেকশনটি সরানো হয়েছে (অন্যান্য কোর্সে অক্ষত আছে)।',
            ]);
        }

        $section->delete();
        Cache::increment('public_courses_cache_version');

        return response()->json([
            'detached' => false,
            'message' => 'সেকশন এবং এর ভেতরের সকল লেসন মুছে ফেলা হয়েছে।',
        ]);
    }

    public function reorderSections(Request $request, Course $course): JsonResponse
    {
        $this->authorizeCourseAccess($course);
        CourseSection::ensurePivotTableExists();

        $validated = $request->validate([
            'section_ids' => ['required', 'array'],
            'section_ids.*' => ['exists:course_sections,id'],
        ]);

        foreach ($validated['section_ids'] as $index => $id) {
            $sortOrder = $index + 1;
            DB::table('course_section_course')
                ->where('course_id', $course->id)
                ->where('course_section_id', $id)
                ->update(['sort_order' => $sortOrder, 'updated_at' => now()]);

            CourseSection::where('id', $id)
                ->where('course_id', $course->id)
                ->update(['sort_order' => $sortOrder]);
        }

        Cache::increment('public_courses_cache_version');

        return response()->json(['message' => 'সেকশনের ক্রম আপডেট করা হয়েছে।']);
    }

    public function storeLesson(Request $request, CourseSection $section): JsonResponse
    {
        $this->authorizeSectionAccess($section);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['nullable', 'string'],
            'video_url' => ['nullable', 'string', 'max:500'],
            'duration_minutes' => ['nullable', 'integer', 'min:0'],
            'is_preview' => ['nullable', 'boolean'],
            'status' => ['required', 'in:draft,published'],
        ]);

        $maxSort = $section->lessons()->max('sort_order') ?? 0;

        $lesson = Lesson::create([
            'course_id' => $section->course_id,
            'section_id' => $section->id,
            'title' => $validated['title'],
            'slug' => Str::slug($validated['title']) . '-' . Str::random(4),
            'content' => $validated['content'] ?? null,
            'video_url' => $validated['video_url'] ?? null,
            'duration_minutes' => (int) ($validated['duration_minutes'] ?? 0),
            'is_preview' => (bool) ($validated['is_preview'] ?? false),
            'status' => $validated['status'],
            'sort_order' => $maxSort + 1,
        ]);

        return response()->json([
            'message' => 'নতুন লেসন যুক্ত হয়েছে।',
            'lesson' => $lesson->load('attachments'),
        ], 201);
    }

    public function updateLesson(Request $request, Lesson $lesson): JsonResponse
    {
        $this->authorizeLessonAccess($lesson);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['nullable', 'string'],
            'video_url' => ['nullable', 'string', 'max:500'],
            'duration_minutes' => ['nullable', 'integer', 'min:0'],
            'is_preview' => ['nullable', 'boolean'],
            'status' => ['required', 'in:draft,published'],
            'section_id' => ['nullable', 'exists:course_sections,id'],
        ]);

        $lesson->update([
            'title' => $validated['title'],
            'content' => $validated['content'] ?? null,
            'video_url' => $validated['video_url'] ?? null,
            'duration_minutes' => (int) ($validated['duration_minutes'] ?? 0),
            'is_preview' => (bool) ($validated['is_preview'] ?? false),
            'status' => $validated['status'],
            'section_id' => $validated['section_id'] ?? $lesson->section_id,
        ]);

        return response()->json([
            'message' => 'লেসন সফলভাবে আপডেট করা হয়েছে।',
            'lesson' => $lesson->fresh('attachments'),
        ]);
    }

    public function deleteLesson(Lesson $lesson): JsonResponse
    {
        $this->authorizeLessonAccess($lesson);

        $lesson->delete();

        return response()->json([
            'message' => 'লেসন মুছে ফেলা হয়েছে।',
        ]);
    }

    public function reorderLessons(Request $request, CourseSection $section): JsonResponse
    {
        $this->authorizeSectionAccess($section);

        $validated = $request->validate([
            'lesson_ids' => ['required', 'array'],
            'lesson_ids.*' => ['exists:lessons,id'],
        ]);

        foreach ($validated['lesson_ids'] as $index => $id) {
            Lesson::where('id', $id)
                ->where('section_id', $section->id)
                ->update(['sort_order' => $index + 1]);
        }

        return response()->json(['message' => 'লেসনের ক্রম পরিবর্তন সফল হয়েছে।']);
    }

    public function duplicateLesson(Lesson $lesson): JsonResponse
    {
        $this->authorizeLessonAccess($lesson);

        $clone = $lesson->replicate();
        $clone->title = $lesson->title . ' (কপি)';
        $clone->slug = Str::slug($clone->title) . '-' . Str::random(4);
        $clone->sort_order = $lesson->sort_order + 1;
        $clone->save();

        foreach ($lesson->attachments as $attachment) {
            $attClone = $attachment->replicate();
            $attClone->lesson_id = $clone->id;
            $attClone->save();
        }

        return response()->json([
            'message' => 'লেসন ক্লোন করা হয়েছে।',
            'lesson' => $clone->load('attachments'),
        ]);
    }

    protected function ensureExamTypeColumn(): void
    {
        if (Schema::hasTable('exams') && !Schema::hasColumn('exams', 'exam_type')) {
            Schema::table('exams', function ($table) {
                $table->string('exam_type', 20)->default('practice')->after('duration_minutes');
                $table->index('exam_type');
            });
        }
    }

    public function getCourseExams(Course $course): JsonResponse
    {
        $this->ensureExamTypeColumn();
        $this->authorizeCourseAccess($course);
        $user = auth()->user();

        $attachedExams = $course->exams()
            ->with(['creator:id,name,email'])
            ->withCount(['questions', 'submissions'])
            ->get();

        // Categorize attached exams:
        // Practice exams list: native practice exams + live exams whose time has expired (auto-transitioned to practice)
        $practiceExams = $attachedExams->filter(function ($e) {
            return ($e->exam_type ?? Exam::TYPE_PRACTICE) === Exam::TYPE_PRACTICE || ($e->isLiveExam() && $e->isLiveExpired());
        })->values();

        // Live exams list: all exams created as live
        $liveExams = $attachedExams->filter(function ($e) {
            return ($e->exam_type ?? Exam::TYPE_PRACTICE) === Exam::TYPE_LIVE;
        })->values();

        $attachedIds = $attachedExams->pluck('id')->toArray();

        // Available exams query (exams not attached to this course)
        $availableQuery = Exam::whereNotIn('id', $attachedIds);

        if (!$user->isAdmin()) {
            $teacherCourseIds = Course::where('instructor_id', $user->id)
                ->orWhereHas('instructors', fn($q) => $q->where('users.id', $user->id))
                ->pluck('id');

            $availableQuery->where(function ($q) use ($user, $teacherCourseIds) {
                $q->where('created_by', $user->id)
                  ->orWhereHas('courses', fn($cq) => $cq->whereIn('courses.id', $teacherCourseIds))
                  ->orWhereIn('course_id', $teacherCourseIds);
            });
        }

        $availableExams = $availableQuery->latest()->get([
            'id', 'title', 'exam_type', 'duration_minutes', 'total_marks', 'pass_marks', 'status', 'start_time', 'end_time'
        ]);

        return response()->json([
            'attached_exams' => $attachedExams,
            'practice_exams' => $practiceExams,
            'live_exams' => $liveExams,
            'available_exams' => $availableExams,
        ]);
    }

    public function storeCourseExam(Request $request, Course $course): JsonResponse
    {
        $this->ensureExamTypeColumn();
        $this->authorizeCourseAccess($course);
        $user = auth()->user();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'exam_type' => ['required', 'in:practice,live'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'start_time' => ['nullable', 'date'],
            'end_time' => ['nullable', 'date'],
            'total_marks' => ['nullable', 'numeric', 'min:0'],
            'pass_marks' => ['nullable', 'numeric', 'min:0'],
            'has_negative_marking' => ['nullable', 'boolean'],
            'negative_marks' => ['nullable', 'numeric', 'min:0'],
            'enable_second_timer_deduction' => ['nullable', 'boolean'],
            'status' => ['nullable', 'in:draft,published,archived'],
            'one_attempt_only' => ['nullable', 'boolean'],
        ]);

        if ($validated['exam_type'] === Exam::TYPE_LIVE) {
            if (empty($validated['start_time']) || empty($validated['end_time'])) {
                return response()->json(['message' => 'লাইভ পরীক্ষার জন্য শুরুর সময় ও শেষের সময় দেওয়া আবশ্যক।'], 422);
            }
            if (strtotime($validated['end_time']) < strtotime($validated['start_time'])) {
                return response()->json(['message' => 'শেষের সময় অবশ্যই শুরুর সময়ের পরবর্তী হতে হবে।'], 422);
            }
        }

        $validated['created_by'] = $user->id;
        $validated['course_id'] = $course->id;
        $validated['status'] = $validated['status'] ?? Exam::STATUS_PUBLISHED;
        $validated['has_negative_marking'] = (bool) ($validated['has_negative_marking'] ?? false);
        $validated['negative_marks'] = $validated['has_negative_marking'] ? ($validated['negative_marks'] ?? 0) : 0;
        $validated['enable_second_timer_deduction'] = (bool) ($validated['enable_second_timer_deduction'] ?? false);
        ExamSetting::ensureSchema();
        $validated['total_marks'] = $validated['total_marks'] ?? 0;
        $validated['one_attempt_only'] = array_key_exists('one_attempt_only', $validated)
            ? (bool) $validated['one_attempt_only']
            : ($validated['exam_type'] === Exam::TYPE_LIVE);

        $exam = Exam::create($validated);

        // Attach to course
        $nextOrder = $course->exams()->count() + 1;
        $course->exams()->syncWithoutDetaching([
            $exam->id => ['order' => $nextOrder],
        ]);

        return response()->json([
            'message' => $exam->exam_type === Exam::TYPE_LIVE 
                ? 'লাইভ পরীক্ষা সফলভাবে তৈরি করা হয়েছে।' 
                : 'প্র্যাকটিস পরীক্ষা সফলভাবে তৈরি করা হয়েছে।',
            'exam' => $exam->load(['creator:id,name,email'])->loadCount(['questions', 'submissions']),
        ], 201);
    }

    public function updateCourseExam(Request $request, Course $course, Exam $exam): JsonResponse
    {
        $this->ensureExamTypeColumn();
        $this->authorizeCourseAccess($course);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'exam_type' => ['required', 'in:practice,live'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'start_time' => ['nullable', 'date'],
            'end_time' => ['nullable', 'date'],
            'total_marks' => ['nullable', 'numeric', 'min:0'],
            'pass_marks' => ['nullable', 'numeric', 'min:0'],
            'has_negative_marking' => ['nullable', 'boolean'],
            'negative_marks' => ['nullable', 'numeric', 'min:0'],
            'enable_second_timer_deduction' => ['nullable', 'boolean'],
            'status' => ['nullable', 'in:draft,published,archived'],
            'one_attempt_only' => ['nullable', 'boolean'],
        ]);

        if ($validated['exam_type'] === Exam::TYPE_LIVE) {
            if (empty($validated['start_time']) || empty($validated['end_time'])) {
                return response()->json(['message' => 'লাইভ পরীক্ষার জন্য শুরুর সময় ও শেষের সময় দেওয়া আবশ্যক।'], 422);
            }
            if (strtotime($validated['end_time']) < strtotime($validated['start_time'])) {
                return response()->json(['message' => 'শেষের সময় অবশ্যই শুরুর সময়ের পরবর্তী হতে হবে।'], 422);
            }
        }

        $validated['has_negative_marking'] = (bool) ($validated['has_negative_marking'] ?? false);
        $validated['negative_marks'] = $validated['has_negative_marking'] ? ($validated['negative_marks'] ?? 0) : 0;
        $validated['enable_second_timer_deduction'] = (bool) ($validated['enable_second_timer_deduction'] ?? false);
        ExamSetting::ensureSchema();
        if (array_key_exists('one_attempt_only', $validated)) {
            $validated['one_attempt_only'] = (bool) $validated['one_attempt_only'];
        } elseif ($validated['exam_type'] !== $exam->exam_type) {
            $validated['one_attempt_only'] = ($validated['exam_type'] === Exam::TYPE_LIVE);
        }

        $exam->update($validated);

        return response()->json([
            'message' => 'পরীক্ষা সফলভাবে আপডেট করা হয়েছে।',
            'exam' => $exam->load(['creator:id,name,email'])->loadCount(['questions', 'submissions']),
        ]);
    }

    public function attachExam(Request $request, Course $course): JsonResponse
    {
        $this->ensureExamTypeColumn();
        $this->authorizeCourseAccess($course);
        $user = auth()->user();

        $validated = $request->validate([
            'exam_id' => ['required', 'exists:exams,id'],
            'exam_type' => ['nullable', 'in:practice,live'],
            'start_time' => ['nullable', 'date'],
            'end_time' => ['nullable', 'date'],
        ]);

        $exam = Exam::findOrFail($validated['exam_id']);

        if (!$user->isAdmin() && $exam->created_by !== $user->id) {
            $hasAccess = $exam->courses()
                ->where(function ($q) use ($user) {
                    $q->where('instructor_id', $user->id)
                      ->orWhereHas('instructors', fn($iq) => $iq->where('users.id', $user->id));
                })
                ->exists();

            if (!$hasAccess && $exam->course_id) {
                $hasAccess = Course::where('id', $exam->course_id)
                    ->where(function ($q) use ($user) {
                        $q->where('instructor_id', $user->id)
                          ->orWhereHas('instructors', fn($iq) => $iq->where('users.id', $user->id));
                    })
                    ->exists();
            }

            if (!$hasAccess) {
                return response()->json(['message' => 'এই পরীক্ষাটি যুক্ত করার অনুমতি আপনার নেই।'], 403);
            }
        }

        if (!empty($validated['exam_type'])) {
            $exam->exam_type = $validated['exam_type'];
            $exam->one_attempt_only = ($validated['exam_type'] === Exam::TYPE_LIVE);
            if ($validated['exam_type'] === Exam::TYPE_LIVE) {
                if (!empty($validated['start_time'])) $exam->start_time = $validated['start_time'];
                if (!empty($validated['end_time'])) $exam->end_time = $validated['end_time'];
            }
            $exam->save();
        }

        $nextOrder = $course->exams()->count() + 1;
        $course->exams()->syncWithoutDetaching([
            $exam->id => ['order' => $nextOrder],
        ]);

        return response()->json([
            'message' => 'কোর্সে পরীক্ষাটি সফলভাবে যুক্ত করা হয়েছে।',
            'attached_exams' => $course->exams()
                ->with(['creator:id,name,email'])
                ->withCount(['questions', 'submissions'])
                ->get(),
        ]);
    }

    public function detachExam(Course $course, Exam $exam): JsonResponse
    {
        $this->authorizeCourseAccess($course);

        $course->exams()->detach($exam->id);

        return response()->json([
            'message' => 'কোর্স থেকে পরীক্ষাটি অপসারণ করা হয়েছে।',
        ]);
    }
}
