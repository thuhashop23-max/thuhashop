<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ExamController extends Controller
{
    protected function ensureExamTypeColumn(): void
    {
        if (Schema::hasTable('exams') && !Schema::hasColumn('exams', 'exam_type')) {
            Schema::table('exams', function ($table) {
                $table->string('exam_type', 20)->default('practice')->after('duration_minutes');
                $table->index('exam_type');
            });
        }
    }
    /**
     * Check if user is authorized to manage the exam
     */
    protected function authorizeExam(User $user, Exam $exam): void
    {
        if ($user->role === User::ROLE_ADMIN) {
            return;
        }

        if ($user->role === User::ROLE_TEACHER) {
            if ($exam->created_by === $user->id) {
                return;
            }

            $isInstructor = $exam->courses()
                ->where(function ($q) use ($user) {
                    $q->where('instructor_id', $user->id)
                      ->orWhereHas('instructors', fn($iq) => $iq->where('users.id', $user->id));
                })
                ->exists();

            if ($isInstructor) {
                return;
            }

            if ($exam->course_id) {
                $isInstructor = Course::where('id', $exam->course_id)
                    ->where(function ($q) use ($user) {
                        $q->where('instructor_id', $user->id)
                          ->orWhereHas('instructors', fn($iq) => $iq->where('users.id', $user->id));
                    })
                    ->exists();

                if ($isInstructor) {
                    return;
                }
            }
        }

        abort(403, 'Unauthorized to manage this exam.');
    }

    /**
     * List all exams (Admin sees all; Teacher sees assigned course exams)
     */
    public function index(Request $request): JsonResponse
    {
        $this->ensureExamTypeColumn();
        $user = $request->user();
        $query = Exam::with(['courses:id,title,slug', 'course:id,title,slug', 'creator:id,name,email'])
            ->withCount(['questions', 'submissions']);

        // Teacher restriction
        if ($user->role === User::ROLE_TEACHER) {
            $courseIds = Course::where('instructor_id', $user->id)
                ->orWhereHas('instructors', fn($q) => $q->where('users.id', $user->id))
                ->pluck('id');

            $query->where(function ($q) use ($user, $courseIds) {
                $q->where('created_by', $user->id)
                  ->orWhereHas('courses', fn($cq) => $cq->whereIn('courses.id', $courseIds))
                  ->orWhereIn('course_id', $courseIds);
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhereHas('courses', fn($cq) => $cq->where('title', 'like', "%{$search}%"))
                  ->orWhereHas('course', fn($cq) => $cq->where('title', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('course_id')) {
            $cid = $request->course_id;
            $query->where(function ($q) use ($cid) {
                $q->where('course_id', $cid)
                  ->orWhereHas('courses', fn($cq) => $cq->where('courses.id', $cid));
            });
        }

        if ($request->status === 'trashed' || $request->boolean('trashed')) {
            $query->onlyTrashed();
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $exams = $query->latest()->paginate($request->integer('per_page', 15));

        return response()->json($exams);
    }

    /**
     * Get eligible courses list for exam creation
     */
    public function coursesList(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Course::select('id', 'title', 'slug', 'status');

        if ($user->role === User::ROLE_TEACHER) {
            $query->where(function ($q) use ($user) {
                $q->where('instructor_id', $user->id)
                  ->orWhereHas('instructors', fn($iq) => $iq->where('users.id', $user->id));
            });
        }

        $courses = $query->orderBy('title')->get();

        return response()->json($courses);
    }

    public function getConfig(): JsonResponse
    {
        $setting = ExamSetting::current();

        return response()->json([
            'second_timer_penalty_marks' => (float) $setting->second_timer_penalty_marks,
        ]);
    }

    public function updateConfig(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'second_timer_penalty_marks' => ['required', 'numeric', 'min:0', 'max:1000'],
        ]);

        $setting = ExamSetting::current();
        $setting->update([
            'second_timer_penalty_marks' => round((float) $validated['second_timer_penalty_marks'], 2),
        ]);

        return response()->json([
            'message' => 'এক্সাম কনফিগারেশন সফলভাবে সংরক্ষিত হয়েছে।',
            'second_timer_penalty_marks' => (float) $setting->second_timer_penalty_marks,
        ]);
    }

    /**
     * Store new Exam
     */
    public function store(Request $request): JsonResponse
    {
        $this->ensureExamTypeColumn();
        ExamSetting::ensureSchema();
        \App\Models\ExamActivityLog::ensureAntiCheatingSchema();
        $user = $request->user();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'course_id' => ['nullable', 'exists:courses,id'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['exists:courses,id'],
            'description' => ['nullable', 'string'],
            'exam_type' => ['nullable', 'in:practice,live'],
            'total_marks' => ['nullable', 'numeric', 'min:0'],
            'pass_marks' => ['nullable', 'numeric', 'min:0'],
            'has_negative_marking' => ['nullable', 'boolean'],
            'negative_marks' => ['nullable', 'numeric', 'min:0'],
            'enable_second_timer_deduction' => ['nullable', 'boolean'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'status' => ['nullable', 'in:draft,published,archived'],
            'start_time' => ['nullable', 'date'],
            'end_time' => ['nullable', 'date', 'after_or_equal:start_time'],
            'one_attempt_only' => ['nullable', 'boolean'],
            'require_phone_verification' => ['nullable', 'boolean'],
            'randomize_questions' => ['nullable', 'boolean'],
            'randomize_options' => ['nullable', 'boolean'],
            'enforce_single_device' => ['nullable', 'boolean'],
            'detect_tab_switching' => ['nullable', 'boolean'],
            'max_tab_switches' => ['nullable', 'integer', 'min:0', 'max:50'],
            'require_admin_verification' => ['nullable', 'boolean'],
        ]);

        $courseIds = $validated['course_ids'] ?? [];
        if (!empty($validated['course_id']) && !in_array($validated['course_id'], $courseIds)) {
            $courseIds[] = $validated['course_id'];
        }
        unset($validated['course_ids']);

        $validated['created_by'] = $user->id;
        $validated['exam_type'] = $validated['exam_type'] ?? Exam::TYPE_PRACTICE;
        $validated['status'] = $validated['status'] ?? Exam::STATUS_PUBLISHED;
        $validated['has_negative_marking'] = (bool) ($validated['has_negative_marking'] ?? false);
        $validated['negative_marks'] = $validated['has_negative_marking'] ? ($validated['negative_marks'] ?? 0) : 0;
        $validated['enable_second_timer_deduction'] = (bool) ($validated['enable_second_timer_deduction'] ?? false);
        $validated['total_marks'] = $validated['total_marks'] ?? 0;
        $validated['one_attempt_only'] = array_key_exists('one_attempt_only', $validated)
            ? (bool) $validated['one_attempt_only']
            : ($validated['exam_type'] === Exam::TYPE_LIVE);
        $validated['require_phone_verification'] = (bool) ($validated['require_phone_verification'] ?? false);
        $validated['randomize_questions'] = array_key_exists('randomize_questions', $validated) ? (bool) $validated['randomize_questions'] : true;
        $validated['randomize_options'] = array_key_exists('randomize_options', $validated) ? (bool) $validated['randomize_options'] : true;
        $validated['enforce_single_device'] = array_key_exists('enforce_single_device', $validated) ? (bool) $validated['enforce_single_device'] : true;
        $validated['detect_tab_switching'] = array_key_exists('detect_tab_switching', $validated) ? (bool) $validated['detect_tab_switching'] : true;
        $validated['max_tab_switches'] = isset($validated['max_tab_switches']) ? (int) $validated['max_tab_switches'] : 3;
        $validated['require_admin_verification'] = (bool) ($validated['require_admin_verification'] ?? false);

        $exam = Exam::create($validated);
        if (!empty($courseIds)) {
            $exam->courses()->sync($courseIds);
        }
        $exam->load(['courses:id,title,slug', 'course:id,title,slug']);

        return response()->json([
            'message' => 'Exam created successfully!',
            'data' => $exam,
        ], 201);
    }

    /**
     * Show single Exam
     */
    public function show(Request $request, Exam $exam): JsonResponse
    {
        $this->authorizeExam($request->user(), $exam);

        $exam->load(['courses:id,title,slug', 'course:id,title,slug', 'creator:id,name,email'])
            ->loadCount(['questions', 'submissions']);

        return response()->json($exam);
    }

    /**
     * Update Exam
     */
    public function update(Request $request, Exam $exam): JsonResponse
    {
        $user = $request->user();
        $this->authorizeExam($user, $exam);
        $this->ensureExamTypeColumn();
        ExamSetting::ensureSchema();
        \App\Models\ExamActivityLog::ensureAntiCheatingSchema();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'course_id' => ['nullable', 'exists:courses,id'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['exists:courses,id'],
            'description' => ['nullable', 'string'],
            'exam_type' => ['nullable', 'in:practice,live'],
            'total_marks' => ['nullable', 'numeric', 'min:0'],
            'pass_marks' => ['nullable', 'numeric', 'min:0'],
            'has_negative_marking' => ['nullable', 'boolean'],
            'negative_marks' => ['nullable', 'numeric', 'min:0'],
            'enable_second_timer_deduction' => ['nullable', 'boolean'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'status' => ['nullable', 'in:draft,published,archived'],
            'start_time' => ['nullable', 'date'],
            'end_time' => ['nullable', 'date', 'after_or_equal:start_time'],
            'one_attempt_only' => ['nullable', 'boolean'],
            'require_phone_verification' => ['nullable', 'boolean'],
            'randomize_questions' => ['nullable', 'boolean'],
            'randomize_options' => ['nullable', 'boolean'],
            'enforce_single_device' => ['nullable', 'boolean'],
            'detect_tab_switching' => ['nullable', 'boolean'],
            'max_tab_switches' => ['nullable', 'integer', 'min:0', 'max:50'],
            'require_admin_verification' => ['nullable', 'boolean'],
        ]);

        if (isset($validated['course_ids'])) {
            $exam->courses()->sync($validated['course_ids']);
            unset($validated['course_ids']);
        }

        $validated['has_negative_marking'] = (bool) ($validated['has_negative_marking'] ?? false);
        $validated['negative_marks'] = $validated['has_negative_marking'] ? ($validated['negative_marks'] ?? 0) : 0;
        $validated['enable_second_timer_deduction'] = (bool) ($validated['enable_second_timer_deduction'] ?? false);
        if (array_key_exists('one_attempt_only', $validated)) {
            $validated['one_attempt_only'] = (bool) $validated['one_attempt_only'];
        } elseif (isset($validated['exam_type']) && $validated['exam_type'] !== $exam->exam_type) {
            $validated['one_attempt_only'] = $validated['exam_type'] === Exam::TYPE_LIVE;
        }

        $exam->update($validated);
        $exam->load(['courses:id,title,slug', 'course:id,title,slug']);

        return response()->json([
            'message' => 'Exam updated successfully!',
            'data' => $exam,
        ]);
    }

    /**
     * Delete Exam
     */
    public function destroy(Request $request, Exam $exam): JsonResponse
    {
        $this->authorizeExam($request->user(), $exam);

        $exam->delete();

        return response()->json([
            'message' => 'পরীক্ষাটি (Exam) ট্র্যাশে সরানো হয়েছে। প্রয়োজনে ট্র্যাশ থেকে পুনরুদ্ধার করা যাবে।',
        ]);
    }

    public function restore(Request $request, $id): JsonResponse
    {
        $exam = Exam::onlyTrashed()->findOrFail($id);
        $this->authorizeExam($request->user(), $exam);
        $exam->restore();

        return response()->json([
            'message' => 'পরীক্ষাটি সফলভাবে পুনরুদ্ধার করা হয়েছে।',
            'exam' => $exam,
        ]);
    }

    public function forceDelete(Request $request, $id): JsonResponse
    {
        $exam = Exam::onlyTrashed()->findOrFail($id);
        $this->authorizeExam($request->user(), $exam);
        $exam->courses()->detach();
        $exam->forceDelete();

        return response()->json([
            'message' => 'পরীক্ষাটি স্থায়ীভাবে মুছে ফেলা হয়েছে।',
        ]);
    }
}
