<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamActivityLog;
use App\Models\ExamQuestion;
use App\Models\ExamSetting;
use App\Models\ExamSubmission;
use App\Models\ExamSubmissionAnswer;
use App\Models\User;
use App\Services\ExamProctoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ExamSubmissionController extends Controller
{
    public function __construct(
        protected ExamProctoringService $proctoringService
    ) {}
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
     * Get course IDs where the user holds an active, non-expired enrollment.
     *
     * @return array<int, int>
     */
    protected function getActiveEnrolledCourseIds(User $user): array
    {
        return Enrollment::where('user_id', $user->id)
            ->where('status', Enrollment::STATUS_ACTIVE)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->pluck('course_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Resolve all course IDs attached to an exam (primary course_id + course_exams pivot).
     *
     * @return array<int, int>
     */
    protected function getExamLinkedCourseIds(Exam $exam): array
    {
        $linkedCourseIds = $exam->relationLoaded('courses')
            ? $exam->courses->pluck('id')->all()
            : $exam->courses()->pluck('courses.id')->all();

        if ($exam->course_id && ! in_array((int) $exam->course_id, $linkedCourseIds, true)) {
            $linkedCourseIds[] = (int) $exam->course_id;
        }

        return array_values(array_unique(array_map('intval', $linkedCourseIds)));
    }

    /**
     * Students may only access/take exams belonging to a course they are actively enrolled in.
     */
    protected function userHasExamAccess(User $user, Exam $exam): bool
    {
        if ($user->role !== User::ROLE_STUDENT) {
            return true;
        }

        $linkedCourseIds = $this->getExamLinkedCourseIds($exam);
        if (empty($linkedCourseIds)) {
            return false;
        }

        return Enrollment::where('user_id', $user->id)
            ->whereIn('course_id', $linkedCourseIds)
            ->where('status', Enrollment::STATUS_ACTIVE)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->exists();
    }

    protected function enrollmentRequiredResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'এই পরীক্ষায় অংশগ্রহণের জন্য আপনাকে সংশ্লিষ্ট কোর্সে এনরোল থাকতে হবে।',
            'error_code' => 'COURSE_ENROLLMENT_REQUIRED',
        ], 403);
    }
    /**
     * Authorize user to evaluate or view all submissions
     */
    protected function authorizeEvaluator(User $user, Exam $exam): void
    {
        if ($user->role === User::ROLE_ADMIN) {
            return;
        }

        if ($user->role === User::ROLE_TEACHER) {
            if ($exam->created_by === $user->id) {
                return;
            }

            // Check if teacher is assigned to any course attached to this exam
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

        abort(403, 'Unauthorized to view or evaluate submissions for this exam.');
    }

    /**
     * List all student submissions for an exam (with rankings)
     */
    public function getSubmissions(Request $request, Exam $exam): JsonResponse
    {
        $this->authorizeEvaluator($request->user(), $exam);
        ExamQuestion::ensureMeritSchema();
        ExamActivityLog::ensureAntiCheatingSchema();

        // Auto-submit any expired in-progress attempts before displaying merit list
        $this->proctoringService->autoSubmitExpiredSubmissions($exam->id);

        $query = ExamSubmission::where('exam_id', $exam->id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->with(['user:id,name,email,phone,phone_verified_at', 'evaluator:id,name', 'verifier:id,name'])
            ->orderByMerit();

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->whereHas('user', function ($uq) use ($search) {
                $uq->where('name', 'like', "%{$search}%")
                   ->orWhere('email', 'like', "%{$search}%")
                   ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('verification_status')) {
            $query->where('verification_status', $request->verification_status);
        }

        if ($request->boolean('flagged_only')) {
            $query->where('is_flagged_suspicious', true);
        }

        $submissions = $query->paginate($request->integer('per_page', 20));

        // Attach true global merit position based on the 4-step Merit Ranking Policy (excludes disqualified & practice attempts on live exams)
        $rankMap = ExamSubmission::getMeritRankMap($exam->id);
        $isLiveExam = $exam->isLiveExam();
        $submissions->getCollection()->transform(function ($sub) use ($rankMap, $isLiveExam) {
            $isExcludedFromLiveMerit = $isLiveExam && ($sub->attempt_type ?? ExamSubmission::ATTEMPT_PRACTICE) !== ExamSubmission::ATTEMPT_LIVE;
            $sub->merit_position = ($sub->verification_status === ExamSubmission::VERIFICATION_DISQUALIFIED || $isExcludedFromLiveMerit)
                ? null
                : ($rankMap[(int) $sub->id] ?? null);
            if ($sub->completion_time_seconds === null) {
                $sub->completion_time_seconds = $sub->getEffectiveCompletionTimeSeconds();
            }
            return $sub;
        });

        // Statistics summary
        $baseCompleted = ExamSubmission::where('exam_id', $exam->id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED]);

        $totalSubmissions = (clone $baseCompleted)->count();
        $evaluatedCount = (clone $baseCompleted)->where('status', 'evaluated')->count();
        $pendingCount = (clone $baseCompleted)->where('status', 'submitted')->count();
        $highestMarks = (clone $baseCompleted)->where('verification_status', '!=', ExamSubmission::VERIFICATION_DISQUALIFIED)->max('obtained_marks') ?? 0;
        $avgMarks = (clone $baseCompleted)->where('verification_status', '!=', ExamSubmission::VERIFICATION_DISQUALIFIED)->avg('obtained_marks') ?? 0;
        $advancedQuestionsCount = ExamQuestion::where('exam_id', $exam->id)->where('is_advanced', true)->count();
        $flaggedCount = (clone $baseCompleted)->where('is_flagged_suspicious', true)->count();
        $verifiedCount = (clone $baseCompleted)->where('verification_status', ExamSubmission::VERIFICATION_VERIFIED)->count();
        $pendingVerificationCount = (clone $baseCompleted)->where('verification_status', ExamSubmission::VERIFICATION_PENDING)->count();
        $disqualifiedCount = (clone $baseCompleted)->where('verification_status', ExamSubmission::VERIFICATION_DISQUALIFIED)->count();

        return response()->json([
            'exam' => $exam->load(['courses:id,title,slug', 'course:id,title,slug']),
            'submissions' => $submissions,
            'stats' => [
                'total_submissions' => $totalSubmissions,
                'evaluated_count' => $evaluatedCount,
                'pending_count' => $pendingCount,
                'highest_marks' => round($highestMarks, 2),
                'average_marks' => round($avgMarks, 2),
                'advanced_questions_count' => $advancedQuestionsCount,
                'flagged_count' => $flaggedCount,
                'verified_count' => $verifiedCount,
                'pending_verification_count' => $pendingVerificationCount,
                'disqualified_count' => $disqualifiedCount,
            ],
        ]);
    }

    /**
     * Get specific submission details for teacher evaluation & anti-cheating verification
     */
    public function getSubmissionDetails(Request $request, Exam $exam, ExamSubmission $submission): JsonResponse
    {
        ExamActivityLog::ensureAntiCheatingSchema();
        $user = $request->user();

        // Student can view their own; Teacher/Admin can view any
        if ($user->role === User::ROLE_STUDENT) {
            if ($submission->user_id !== $user->id) {
                abort(403, 'Unauthorized.');
            }
        } else {
            $this->authorizeEvaluator($user, $exam);
        }

        if ($submission->exam_id !== $exam->id) {
            abort(404, 'Submission does not match exam.');
        }

        $relations = [
            'user:id,name,email,phone,phone_verified_at',
            'evaluator:id,name',
            'verifier:id,name',
            'answers.question',
        ];
        if ($user->role !== User::ROLE_STUDENT) {
            $relations[] = 'activityLogs';
        }

        $submission->load($relations);

        $submission->merit_position = $submission->verification_status === ExamSubmission::VERIFICATION_DISQUALIFIED
            ? null
            : $submission->getMeritPosition();

        return response()->json([
            'exam' => $exam,
            'submission' => $submission,
        ]);
    }

    /**
     * Admin / Teacher verifies, flags, or disqualifies an exam result (Admin Result Verification)
     */
    public function verifySubmission(Request $request, Exam $exam, ExamSubmission $submission): JsonResponse
    {
        ExamActivityLog::ensureAntiCheatingSchema();
        $user = $request->user();
        $this->authorizeEvaluator($user, $exam);

        if ($submission->exam_id !== $exam->id) {
            abort(404, 'Submission does not match exam.');
        }

        $validated = $request->validate([
            'verification_status' => ['required', 'in:pending,verified,flagged,disqualified'],
            'verification_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $oldStatus = $submission->verification_status;
        $submission->update([
            'verification_status' => $validated['verification_status'],
            'verification_notes' => $validated['verification_notes'] ?? null,
            'verified_by' => $user->id,
            'verified_at' => now(),
            'is_flagged_suspicious' => $validated['verification_status'] === ExamSubmission::VERIFICATION_FLAGGED
                ? true
                : $submission->is_flagged_suspicious,
        ]);

        AuditLog::log('exam_result_verified', 'ExamSubmission', $submission->id, ['verification_status' => $oldStatus], [
            'exam_id' => $exam->id,
            'verification_status' => $validated['verification_status'],
            'notes' => $validated['verification_notes'] ?? null,
        ]);

        $submission->refresh()->load(['user:id,name,email,phone,phone_verified_at', 'evaluator:id,name', 'verifier:id,name', 'activityLogs']);
        $submission->merit_position = $submission->verification_status === ExamSubmission::VERIFICATION_DISQUALIFIED
            ? null
            : $submission->getMeritPosition();

        $msgMap = [
            'verified' => 'ফলাফলটি সফলভাবে যাচাই ও অনুমোদন (Verified) করা হয়েছে!',
            'flagged' => 'ফলাফলটি সন্দেহজনক (Flagged) হিসেবে চিহ্নিত করা হয়েছে।',
            'disqualified' => 'অসদুপায়ের কারণে এই ফলাফলটি বাতিল (Disqualified) করা হয়েছে এবং মেধাতালিকা থেকে বাদ দেওয়া হয়েছে।',
            'pending' => 'ফলাফলটি যাচাই অপেক্ষমাণ (Pending) অবস্থায় নেওয়া হয়েছে।',
        ];

        return response()->json([
            'message' => $msgMap[$validated['verification_status']] ?? 'Verification status updated.',
            'submission' => $submission,
        ]);
    }

    /**
     * Bulk verify all clean (non-flagged) pending submissions of an exam
     */
    public function bulkVerifyCleanSubmissions(Request $request, Exam $exam): JsonResponse
    {
        ExamActivityLog::ensureAntiCheatingSchema();
        $user = $request->user();
        $this->authorizeEvaluator($user, $exam);

        $updatedCount = ExamSubmission::where('exam_id', $exam->id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->where('verification_status', ExamSubmission::VERIFICATION_PENDING)
            ->where('is_flagged_suspicious', false)
            ->update([
                'verification_status' => ExamSubmission::VERIFICATION_VERIFIED,
                'verified_by' => $user->id,
                'verified_at' => now(),
            ]);

        AuditLog::log('exam_results_bulk_verified', 'Exam', $exam->id, null, [
            'verified_count' => $updatedCount,
        ]);

        return response()->json([
            'message' => "সন্দেহমুক্ত {$updatedCount} টি ফলাফল এক ক্লিকে যাচাই (Verified) করা হয়েছে!",
            'verified_count' => $updatedCount,
        ]);
    }

    /**
     * List all suspicious activity logs for an exam
     */
    public function getExamActivityLogs(Request $request, Exam $exam): JsonResponse
    {
        ExamActivityLog::ensureAntiCheatingSchema();
        $this->authorizeEvaluator($request->user(), $exam);

        $logs = ExamActivityLog::where('exam_id', $exam->id)
            ->with(['user:id,name,phone,email'])
            ->orderByDesc('occurred_at')
            ->paginate($request->integer('per_page', 30));

        return response()->json($logs);
    }

    /**
     * Teacher / Admin evaluates written paper answers
     */
    public function evaluateSubmission(Request $request, Exam $exam, ExamSubmission $submission): JsonResponse
    {
        $user = $request->user();
        $this->authorizeEvaluator($user, $exam);

        if ($submission->exam_id !== $exam->id) {
            abort(404, 'Submission does not match exam.');
        }

        $validated = $request->validate([
            'evaluation_notes' => ['nullable', 'string'],
            'evaluations' => ['required', 'array'],
            'evaluations.*.answer_id' => ['required', 'integer', 'exists:exam_submission_answers,id'],
            'evaluations.*.marks_obtained' => ['required', 'numeric', 'min:0'],
            'evaluations.*.feedback' => ['nullable', 'string'],
            'evaluations.*.attachments' => ['nullable', 'array'],
        ]);

        DB::transaction(function () use ($validated, $exam, $submission, $user) {
            ExamQuestion::ensureMeritSchema();
            ExamSetting::ensureSchema();

            $answersWithQuestions = ExamSubmissionAnswer::where('submission_id', $submission->id)
                ->with('question')
                ->get()
                ->keyBy('id');

            foreach ($validated['evaluations'] as $item) {
                $existingAnswer = $answersWithQuestions->get($item['answer_id']);
                $updateData = [
                    'marks_obtained' => $item['marks_obtained'],
                    'teacher_feedback' => $item['feedback'] ?? null,
                ];

                if ($existingAnswer && $existingAnswer->question && $existingAnswer->question->question_type === ExamQuestion::TYPE_WRITTEN_PAPER) {
                    $updateData['is_correct'] = ((float) $item['marks_obtained']) > 0;
                }

                if (array_key_exists('attachments', $item) && is_array($item['attachments'])) {
                    $updateData['attachments'] = $item['attachments'];
                }

                ExamSubmissionAnswer::where('id', $item['answer_id'])
                    ->where('submission_id', $submission->id)
                    ->update($updateData);
            }

            // Recalculate total obtained marks, total_correct, and advanced_correct_count
            $refreshedAnswers = ExamSubmissionAnswer::where('submission_id', $submission->id)
                ->with('question:id,is_advanced')
                ->get();

            $totalMarksObtained = (float) $refreshedAnswers->sum('marks_obtained');
            $secondTimerPenalty = ($exam->enable_second_timer_deduction && $submission->is_second_timer)
                ? max(0.0, (float) ($submission->second_timer_penalty ?? 0))
                : 0.0;
            $finalScore = round($totalMarksObtained - (float) $submission->negative_marks_deducted - $secondTimerPenalty, 2);
            $totalCorrect = $refreshedAnswers->where('is_correct', true)->count();
            $advancedCorrect = $refreshedAnswers->filter(fn($a) => $a->is_correct === true && $a->question && $a->question->is_advanced)->count();

            $submission->update([
                'obtained_marks' => $finalScore,
                'total_correct' => $totalCorrect,
                'advanced_correct_count' => $advancedCorrect,
                'status' => ExamSubmission::STATUS_EVALUATED,
                'evaluated_by' => $user->id,
                'evaluation_notes' => $validated['evaluation_notes'] ?? null,
                'evaluated_at' => now(),
            ]);
        });

        $submission->refresh()->load(['user:id,name,email', 'evaluator:id,name', 'answers.question']);
        $submission->merit_position = $submission->getMeritPosition();

        return response()->json([
            'message' => 'Submission evaluated and graded successfully!',
            'submission' => $submission,
        ]);
    }

    /**
     * Get all published exams available for the student
     */
    public function studentAvailableExams(Request $request): JsonResponse
    {
        $this->ensureExamTypeColumn();
        ExamActivityLog::ensureAntiCheatingSchema();
        $user = $request->user();

        // Active, non-expired enrolled courses of the student
        $enrolledCourseIds = $this->getActiveEnrolledCourseIds($user);

        if ($user->role === User::ROLE_STUDENT && empty($enrolledCourseIds)) {
            return response()->json([
                'exams' => [],
                'total_available' => 0,
            ]);
        }

        // Query published exams scoped strictly to the student's enrolled courses
        $query = Exam::where('status', Exam::STATUS_PUBLISHED)
            ->with([
                'courses:id,title,slug',
                'course:id,title,slug',
            ])
            ->withCount('questions');

        if ($user->role === User::ROLE_STUDENT) {
            $query->where(function ($q) use ($enrolledCourseIds) {
                $q->whereIn('course_id', $enrolledCourseIds)
                    ->orWhereHas('courses', fn ($cq) => $cq->whereIn('courses.id', $enrolledCourseIds));
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $exams = $query->latest()->get();

        // Get user's latest completed submission per exam_id and total completed attempt counts
        $submissions = ExamSubmission::where('user_id', $user->id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->orderBy('submitted_at', 'asc')
            ->orderBy('id', 'asc')
            ->get()
            ->keyBy('exam_id');

        $attemptCounts = ExamSubmission::where('user_id', $user->id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->selectRaw('exam_id, COUNT(*) as attempts_count')
            ->groupBy('exam_id')
            ->pluck('attempts_count', 'exam_id');

        $inProgress = ExamSubmission::where('user_id', $user->id)
            ->where('status', ExamSubmission::STATUS_IN_PROGRESS)
            ->orderBy('id', 'asc')
            ->get()
            ->keyBy('exam_id');

        $formatted = $exams->map(function ($exam) use ($enrolledCourseIds, $submissions, $attemptCounts, $inProgress, $user) {
            $linkedCourseIds = $this->getExamLinkedCourseIds($exam);

            // Strict course-enrollment enforcement: only actively enrolled students (or staff) have access
            $isOpenToAll = false;
            $isEnrolled = ($user->role !== User::ROLE_STUDENT)
                || (! empty($linkedCourseIds) && ! empty(array_intersect($linkedCourseIds, $enrolledCourseIds)));

            $submission = $submissions->get($exam->id);
            $activeSubmission = $inProgress->get($exam->id);

            $isLive = ($exam->exam_type ?? Exam::TYPE_PRACTICE) === Exam::TYPE_LIVE;
            $isLiveActive = $exam->isLiveActive();
            $isLiveUpcoming = $exam->isLiveUpcoming();
            $isLiveExpired = $exam->isLiveExpired();
            $effectiveType = $exam->effective_type;

            return [
                'id' => $exam->id,
                'title' => $exam->title,
                'description' => $exam->description,
                'exam_type' => $exam->exam_type ?? Exam::TYPE_PRACTICE,
                'effective_type' => $effectiveType,
                'total_marks' => (float) $exam->total_marks,
                'pass_marks' => (float) $exam->pass_marks,
                'duration_minutes' => (int) $exam->duration_minutes,
                'has_negative_marking' => (bool) $exam->has_negative_marking,
                'negative_marks' => (float) $exam->negative_marks,
                'questions_count' => (int) $exam->questions_count,
                'start_time' => $exam->start_time ? $exam->start_time->toISOString() : null,
                'end_time' => $exam->end_time ? $exam->end_time->toISOString() : null,
                'status' => $exam->status,
                'courses' => $exam->courses,
                'course' => $exam->course,
                'is_open_to_all' => $isOpenToAll,
                'is_enrolled' => $isEnrolled,
                'is_live' => $isLive,
                'is_live_active' => $isLiveActive,
                'is_live_upcoming' => $isLiveUpcoming,
                'is_live_expired' => $isLiveExpired,
                'is_upcoming' => $isLiveUpcoming,
                'is_expired' => $isLiveExpired,
                'one_attempt_only' => (bool) ($exam->one_attempt_only ?? false),
                'can_retake' => $exam->allowsRetake(),
                'attempts_count' => (int) ($attemptCounts->get($exam->id) ?? 0),
                'has_submitted' => $submission !== null,
                'in_progress' => $activeSubmission !== null,
                'submission' => $submission ? [
                    'id' => $submission->id,
                    'obtained_marks' => (float) $submission->obtained_marks,
                    'total_marks' => (float) $submission->total_marks,
                    'status' => $submission->status,
                    'submitted_at' => $submission->submitted_at ? $submission->submitted_at->toISOString() : null,
                ] : null,
            ];
        });

        return response()->json([
            'exams' => $formatted,
            'total_available' => $formatted->filter(fn($e) => !$e['has_submitted'] && $e['is_enrolled'] && !$e['is_live_upcoming'])->count(),
        ]);
    }

    /**
     * Get all exam submissions and performance progress for the authenticated student
     */
    public function studentMyExams(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = ExamSubmission::where('user_id', $user->id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->with([
                'exam' => function ($q) {
                    $q->select('id', 'title', 'exam_type', 'total_marks', 'duration_minutes', 'has_negative_marking', 'negative_marks')
                      ->with(['courses:id,title,slug']);
                },
                'evaluator:id,name',
            ])
            ->latest('submitted_at');

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->whereHas('exam', function ($eq) use ($search) {
                $eq->where('title', 'like', "%{$search}%");
            });
        }

        $submissions = $query->paginate($request->integer('per_page', 15));

        // Compute merit positions for each submission
        $submissions->getCollection()->transform(function ($sub) {
            $sub->merit_position = $sub->exam ? $this->resolveMeritPosition($sub, $sub->exam) : $sub->getMeritPosition();
            if ($sub->completion_time_seconds === null) {
                $sub->completion_time_seconds = $sub->getEffectiveCompletionTimeSeconds();
            }
            $sub->total_participants = ExamSubmission::where('exam_id', $sub->exam_id)
                ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
                ->when($sub->exam && $sub->exam->isLiveExam(), fn($q) => $q->where('attempt_type', ExamSubmission::ATTEMPT_LIVE))
                ->count();
            return $sub;
        });

        // Compute overall student progress analytics
        $allUserSubmissions = ExamSubmission::where('user_id', $user->id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->get();

        $totalExams = $allUserSubmissions->count();
        $totalQuestionsAttempted = (int) $allUserSubmissions->sum('total_answered');
        $totalCorrect = (int) $allUserSubmissions->sum('total_correct');
        $totalWrong = (int) $allUserSubmissions->sum('total_wrong');
        $totalMarksPossible = (float) $allUserSubmissions->sum('total_marks');
        $totalMarksObtained = (float) $allUserSubmissions->sum('obtained_marks');

        $averageScore = $totalExams > 0 ? round($totalMarksObtained / $totalExams, 2) : 0;
        $accuracyRate = $totalQuestionsAttempted > 0 ? round(($totalCorrect / $totalQuestionsAttempted) * 100, 1) : 0;
        $overallPercentage = $totalMarksPossible > 0 ? round(($totalMarksObtained / $totalMarksPossible) * 100, 1) : 0;

        return response()->json([
            'submissions' => $submissions,
            'progress' => [
                'total_exams' => $totalExams,
                'total_questions_attempted' => $totalQuestionsAttempted,
                'total_correct' => $totalCorrect,
                'total_wrong' => $totalWrong,
                'accuracy_rate' => $accuracyRate,
                'average_score' => $averageScore,
                'overall_percentage' => $overallPercentage,
            ],
        ]);
    }

    /**
     * Get Course-based Student Leaderboard
     */
    public function studentLeaderboard(Request $request): JsonResponse
    {
        $user = $request->user();

        // 1. Fetch all active, non-expired enrolled courses of the student
        $enrollments = Enrollment::where('user_id', $user->id)
            ->where('status', Enrollment::STATUS_ACTIVE)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->with(['course:id,title,slug,thumbnail'])
            ->get();

        $enrolledCourses = $enrollments->map(function ($enr) {
            if (!$enr->course) return null;
            return [
                'id' => $enr->course->id,
                'title' => $enr->course->title,
                'slug' => $enr->course->slug,
                'thumbnail' => $enr->course->thumbnail,
            ];
        })->filter()->values();

        // Only admins/teachers preview published courses when they have no personal enrollments
        if ($enrolledCourses->isEmpty() && $user->role !== User::ROLE_STUDENT) {
            $enrolledCourses = Course::where('status', Course::STATUS_PUBLISHED)
                ->select('id', 'title', 'slug', 'thumbnail')
                ->take(10)
                ->get();
        }

        // 2. Determine selected course (strictly restrict students to their enrolled courses)
        $allowedCourseIds = $enrolledCourses->pluck('id')->map(fn ($id) => (int) $id)->all();
        $selectedCourseId = $request->input('course_id');
        if ($selectedCourseId !== 'all') {
            if ($selectedCourseId) {
                $requestedId = (int) $selectedCourseId;
                $selectedCourseId = ($user->role !== User::ROLE_STUDENT || in_array($requestedId, $allowedCourseIds, true))
                    ? $requestedId
                    : ($allowedCourseIds[0] ?? 'all');
            } else {
                // Default to the first enrolled course if available
                $selectedCourseId = $enrolledCourses->first() ? $enrolledCourses->first()['id'] ?? $enrolledCourses->first()->id : 'all';
            }
        }

        // 3. Find published LIVE exams for this course or all enrolled courses
        // Practice exams never appear on the leaderboard; expired live exams remain here only for
        // historical attempts taken while the exam was still live (attempt_type = 'live').
        ExamActivityLog::ensureAntiCheatingSchema();
        if ($selectedCourseId && $selectedCourseId !== 'all') {
            $examIds = Exam::where(function ($q) use ($selectedCourseId) {
                    $q->where('course_id', $selectedCourseId)
                      ->orWhereHas('courses', fn($cq) => $cq->where('courses.id', $selectedCourseId));
                })
                ->where('status', Exam::STATUS_PUBLISHED)
                ->where('exam_type', Exam::TYPE_LIVE)
                ->pluck('id');
        } else {
            $enrolledIds = collect($enrolledCourses)->pluck('id')->filter()->toArray();
            $examIds = Exam::where(function ($q) use ($enrolledIds) {
                    $q->whereIn('course_id', $enrolledIds)
                      ->orWhereHas('courses', fn($cq) => $cq->whereIn('courses.id', $enrolledIds));
                })
                ->where('status', Exam::STATUS_PUBLISHED)
                ->where('exam_type', Exam::TYPE_LIVE)
                ->pluck('id');
        }

        // 4. Time period filter ('week' | 'month' | 'all') — strictly only live attempts!
        $period = $request->input('period', 'week'); // default to 'week' like in the design!
        $submissionsQuery = ExamSubmission::whereIn('exam_id', $examIds)
            ->where('attempt_type', ExamSubmission::ATTEMPT_LIVE)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->where(function ($q) {
                $q->whereNull('verification_status')
                  ->orWhere('verification_status', '!=', ExamSubmission::VERIFICATION_DISQUALIFIED);
            });

        if ($period === 'week') {
            $submissionsQuery->where('submitted_at', '>=', now()->startOfWeek());
        } elseif ($period === 'month') {
            $submissionsQuery->where('submitted_at', '>=', now()->startOfMonth());
        }

        // 5. Aggregate student points with 4-step Merit Ranking Policy tie-breakers
        // Count at most one (first) submission per (exam_id, user_id) so practice retakes cannot inflate leaderboard points
        ExamQuestion::ensureMeritSchema();
        $firstSubmissionIds = (clone $submissionsQuery)
            ->selectRaw('MIN(id) as id')
            ->groupBy('exam_id', 'user_id')
            ->pluck('id');

        $rankingsData = ExamSubmission::whereIn('id', $firstSubmissionIds)
            ->select(
                'user_id',
                DB::raw('ROUND(SUM(obtained_marks), 2) as total_points'),
                DB::raw('SUM(total_correct) as total_correct_answers'),
                DB::raw('SUM(advanced_correct_count) as total_advanced_correct'),
                DB::raw('SUM(COALESCE(completion_time_seconds, 0)) as total_completion_seconds'),
                DB::raw('COUNT(id) as exams_count'),
                DB::raw('MAX(submitted_at) as latest_submission_at')
            )
            ->groupBy('user_id')
            ->orderByDesc('total_points')
            ->orderByDesc('total_correct_answers')
            ->orderByDesc('total_advanced_correct')
            ->orderBy('total_completion_seconds', 'asc')
            ->orderBy('latest_submission_at', 'asc')
            ->with(['user:id,name,email,phone'])
            ->get();

        // 6. Format leaderboard and current user ranking
        $leaderboard = [];
        $currentUserRanking = null;

        foreach ($rankingsData as $index => $item) {
            $rank = $index + 1;
            $u = $item->user;
            $isMe = ($item->user_id === $user->id);

            $entry = [
                'rank' => $rank,
                'user_id' => $item->user_id,
                'name' => $u ? $u->name : 'শিক্ষার্থী',
                'total_points' => (float) $item->total_points,
                'total_correct' => (int) ($item->total_correct_answers ?? 0),
                'total_advanced_correct' => (int) ($item->total_advanced_correct ?? 0),
                'total_completion_seconds' => (int) ($item->total_completion_seconds ?? 0),
                'exams_count' => (int) $item->exams_count,
                'is_current_user' => $isMe,
            ];

            $leaderboard[] = $entry;

            if ($isMe) {
                $currentUserRanking = $entry;
            }
        }

        // If current user has no submissions in this view
        if (!$currentUserRanking) {
            $currentUserRanking = [
                'rank' => null,
                'user_id' => $user->id,
                'name' => $user->name,
                'total_points' => 0,
                'exams_count' => 0,
                'is_current_user' => true,
            ];
        }

        return response()->json([
            'enrolled_courses' => $enrolledCourses,
            'selected_course_id' => $selectedCourseId,
            'period' => $period,
            'total_participants' => count($leaderboard),
            'leaderboard' => $leaderboard,
            'current_user' => $currentUserRanking,
        ]);
    }

    /**
     * Get full question-by-question review and analysis for a student submission
     */
    public function studentSubmissionReview(Request $request, ExamSubmission $submission): JsonResponse
    {
        $user = $request->user();

        // Must be the owner, or teacher/admin
        if ($user->role === User::ROLE_STUDENT && $submission->user_id !== $user->id) {
            abort(403, 'Unauthorized access to this exam review.');
        }

        $exam = $submission->exam()->with(['courses:id,title,slug', 'course:id,title,slug'])->first();
        if (!$exam) {
            abort(404, 'Exam not found.');
        }

        if (! $this->userHasExamAccess($user, $exam)) {
            abort(403, 'এই পরীক্ষার প্রশ্ন ও ফলাফল দেখার জন্য আপনাকে সংশ্লিষ্ট কোর্সে এনরোল থাকতে হবে।');
        }

        // Load all questions of the exam in order
        $questions = ExamQuestion::where('exam_id', $exam->id)
            ->orderBy('order')
            ->get();

        // Load submission answers indexed by question_id
        $submissionAnswers = ExamSubmissionAnswer::where('submission_id', $submission->id)
            ->get()
            ->keyBy('question_id');

        // Build question review item
        $reviewedQuestions = $questions->map(function ($q) use ($submissionAnswers, $exam) {
            $answer = $submissionAnswers->get($q->id);
            $hasAnswered = $answer !== null && !empty($answer->student_answer);
            $isCorrect = $answer ? (bool) $answer->is_correct : false;

            return [
                'id' => $q->id,
                'question_text' => $q->question_text,
                'question_type' => $q->question_type,
                'marks' => (float) $q->marks,
                'is_advanced' => (bool) ($q->is_advanced ?? false),
                'attachment_url' => $q->attachment_url,
                'explanation' => $q->explanation,
                'options' => $q->options ?? [],
                'correct_answers' => $q->correct_answers ?? [],
                'student_answer' => $answer ? $answer->student_answer : null,
                'attachments' => $answer ? ($answer->attachments ?? []) : [],
                'is_answered' => $hasAnswered || ($answer && !empty($answer->attachments)),
                'is_correct' => $isCorrect,
                'marks_obtained' => $answer ? (float) $answer->marks_obtained : 0.0,
                'teacher_feedback' => $answer ? $answer->teacher_feedback : null,
            ];
        });

        $submission->merit_position = $this->resolveMeritPosition($submission, $exam);
        $totalParticipants = ExamSubmission::where('exam_id', $submission->exam_id)
            ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
            ->when($exam->isLiveExam(), fn($q) => $q->where('attempt_type', ExamSubmission::ATTEMPT_LIVE))
            ->count();

        return response()->json([
            'submission' => $submission->load(['user:id,name,email,phone', 'evaluator:id,name']),
            'exam' => $exam,
            'merit_position' => $submission->merit_position,
            'total_participants' => $totalParticipants,
            'questions' => $reviewedQuestions,
        ]);
    }

    /**
     * Student starts or retrieves an exam session (with full Anti-Cheating protections):
     * - One Account, One Attempt
     * - Mobile Number Verification Gate
     * - Single Device Lock during active exam
     * - Per-student Question & Option Randomization
     * - Authoritative Server-Side Exam Timer & Auto-Submit if expired
     */
    public function studentStartExam(Request $request, Exam $exam): JsonResponse
    {
        ExamQuestion::ensureMeritSchema();
        ExamActivityLog::ensureAntiCheatingSchema();
        ExamSetting::ensureSchema();

        $user = $request->user();

        if (! $this->userHasExamAccess($user, $exam)) {
            return $this->enrollmentRequiredResponse();
        }

        if ($exam->status !== Exam::STATUS_PUBLISHED) {
            return response()->json(['message' => 'This exam is not currently published.'], 400);
        }

        if ($exam->isLiveUpcoming()) {
            return response()->json([
                'message' => 'এই লাইভ পরীক্ষাটি এখনো শুরু হয়নি। শুরুর সময়: ' . ($exam->start_time ? $exam->start_time->format('d M Y, h:i A') : ''),
            ], 400);
        }

        // Feature 2: Mobile Number Verification check (for students when enabled on the exam)
        if ($exam->require_phone_verification && $user->role === User::ROLE_STUDENT && ! $user->phone_verified_at) {
            return response()->json([
                'message' => 'এই পরীক্ষায় অংশগ্রহণ করতে আগে আপনার মোবাইল নম্বর OTP দিয়ে যাচাই (Verify) করতে হবে।',
                'error_code' => 'PHONE_VERIFICATION_REQUIRED',
                'phone' => $user->phone,
            ], 403);
        }

        $canRetake = $exam->allowsRetake();

        // Feature 1: One Account, One Attempt (only when retake is NOT allowed)
        if (! $canRetake) {
            $existing = ExamSubmission::where('exam_id', $exam->id)
                ->where('user_id', $user->id)
                ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
                ->latest('id')
                ->first();

            if ($existing) {
                $existing->merit_position = $this->resolveMeritPosition($existing, $exam);
                return response()->json([
                    'already_submitted' => true,
                    'can_retake' => false,
                    'submission' => $existing->load(['answers.question', 'verifier:id,name']),
                    'exam' => $exam->load(['courses:id,title', 'course:id,title']),
                ]);
            }
        }

        // 2nd Timer Prompt Gate (ask 1st Timer vs 2nd Timer before starting timer if not already in progress)
        $hasInProgress = ExamSubmission::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->where('status', ExamSubmission::STATUS_IN_PROGRESS)
            ->exists();

        $candidateType = $request->query('candidate_type');
        $isSecondTimer = false;
        $secondTimerPenalty = 0.0;

        if (! $hasInProgress && $exam->enable_second_timer_deduction) {
            if (! in_array($candidateType, ['first_timer', 'second_timer'], true)) {
                $configuredPenalty = (float) ExamSetting::current()->second_timer_penalty_marks;
                return response()->json([
                    'requires_candidate_type_selection' => true,
                    'second_timer_penalty_marks' => $configuredPenalty,
                    'exam' => $exam->load(['courses:id,title', 'course:id,title']),
                ]);
            }

            $isSecondTimer = ($candidateType === 'second_timer');
            $secondTimerPenalty = $isSecondTimer
                ? max(0.0, (float) ExamSetting::current()->second_timer_penalty_marks)
                : 0.0;
        }

        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken && isset($currentToken->id) ? (string) $currentToken->id : null;
        $sessionTokenHash = $currentTokenId ? hash('sha256', $currentTokenId) : null;

        // Feature 7: Enforce Single Device during active exam (revoke all OTHER device tokens)
        if ($exam->enforce_single_device && $user->role === User::ROLE_STUDENT && $currentTokenId) {
            $user->tokens()->where('id', '!=', $currentToken->id)->delete();
        }

        $allQuestions = $exam->questions()
            ->orderBy('order')
            ->select('id', 'exam_id', 'question_text', 'question_type', 'marks', 'attachment_url', 'options', 'order')
            ->get();

        // Atomic create-or-resume inside transaction
        $submission = DB::transaction(function () use ($exam, $user, $allQuestions, $sessionTokenHash, $request, $canRetake, $isSecondTimer, $secondTimerPenalty) {
            $subQuery = ExamSubmission::where('exam_id', $exam->id)
                ->where('user_id', $user->id);

            if ($canRetake) {
                $subQuery->where('status', ExamSubmission::STATUS_IN_PROGRESS);
            }

            $existingSub = $subQuery->latest('id')->lockForUpdate()->first();

            if ($existingSub) {
                // Backfill server expires_at if missing on legacy in-progress row
                if ($existingSub->status === ExamSubmission::STATUS_IN_PROGRESS && ! $existingSub->expires_at) {
                    $existingSub->expires_at = $this->proctoringService->calculateServerExpiresAt($exam, $existingSub->started_at ?: now());
                }

                // Detect device/session change when resuming an in-progress exam
                if (
                    $existingSub->status === ExamSubmission::STATUS_IN_PROGRESS
                    && $exam->enforce_single_device
                    && $sessionTokenHash
                    && $existingSub->exam_session_token
                    && ! hash_equals($existingSub->exam_session_token, $sessionTokenHash)
                ) {
                    $this->proctoringService->logActivity(
                        $existingSub,
                        'multiple_device_detected',
                        ExamActivityLog::SEVERITY_CRITICAL,
                        [
                            'reason' => 'Exam resumed from a different login session/device',
                            'start_ip' => $existingSub->start_ip,
                            'current_ip' => $request->ip(),
                        ],
                        $request->ip(),
                        $request->userAgent()
                    );
                    $existingSub->exam_session_token = $sessionTokenHash;
                }

                // Generate randomization orders if missing
                if ($existingSub->status === ExamSubmission::STATUS_IN_PROGRESS) {
                    if (empty($existingSub->question_order)) {
                        $qIds = $allQuestions->pluck('id')->map(fn ($id) => (int) $id)->toArray();
                        $existingSub->question_order = $exam->randomize_questions
                            ? $this->proctoringService->secureShuffle($qIds)
                            : $qIds;
                    }
                    if (empty($existingSub->option_orders) && $exam->randomize_options) {
                        $optOrders = [];
                        foreach ($allQuestions as $q) {
                            if (is_array($q->options) && count($q->options) > 1) {
                                $optIds = array_map(fn ($o) => (string) ($o['id'] ?? ''), $q->options);
                                $optOrders[(string) $q->id] = $this->proctoringService->secureShuffle($optIds);
                            }
                        }
                        $existingSub->option_orders = $optOrders;
                    }
                    $existingSub->save();
                }

                return $existingSub;
            }

            // Brand new attempt: compute server timer + question & option randomization
            $startedAt = now();
            $expiresAt = $this->proctoringService->calculateServerExpiresAt($exam, $startedAt);

            $qIds = $allQuestions->pluck('id')->map(fn ($id) => (int) $id)->toArray();
            $questionOrder = $exam->randomize_questions
                ? $this->proctoringService->secureShuffle($qIds)
                : $qIds;

            $optionOrders = [];
            if ($exam->randomize_options) {
                foreach ($allQuestions as $q) {
                    if (is_array($q->options) && count($q->options) > 1) {
                        $optIds = array_map(fn ($o) => (string) ($o['id'] ?? ''), $q->options);
                        $optionOrders[(string) $q->id] = $this->proctoringService->secureShuffle($optIds);
                    }
                }
            }

            return ExamSubmission::create([
                'exam_id' => $exam->id,
                'user_id' => $user->id,
                'started_at' => $startedAt,
                'expires_at' => $expiresAt,
                'question_order' => $questionOrder,
                'option_orders' => $optionOrders,
                'total_marks' => $exam->total_marks,
                'total_questions' => $allQuestions->count(),
                'is_second_timer' => $isSecondTimer,
                'second_timer_penalty' => $secondTimerPenalty,
                'status' => ExamSubmission::STATUS_IN_PROGRESS,
                'attempt_type' => $exam->effective_type === Exam::TYPE_LIVE
                    ? ExamSubmission::ATTEMPT_LIVE
                    : ExamSubmission::ATTEMPT_PRACTICE,
                'exam_session_token' => $sessionTokenHash,
                'start_ip' => $request->ip(),
                'start_user_agent' => substr((string) ($request->userAgent() ?: ''), 0, 500),
            ]);
        });

        // If already submitted (race condition guard)
        if ($submission->status !== ExamSubmission::STATUS_IN_PROGRESS) {
            $submission->merit_position = $this->resolveMeritPosition($submission, $exam);
            return response()->json([
                'already_submitted' => true,
                'submission' => $submission->load(['answers.question', 'verifier:id,name']),
                'exam' => $exam->load(['courses:id,title', 'course:id,title']),
            ]);
        }

        // Feature 5 & 6: If server-side timer has ALREADY expired, auto-submit immediately!
        if ($submission->isServerTimeExpired(0)) {
            $draftPayload = $this->proctoringService->normalizeDraftAnswersToPayload($submission->draft_answers ?? []);
            $this->proctoringService->logActivity(
                $submission,
                'auto_submitted_timeout',
                ExamActivityLog::SEVERITY_LOW,
                ['source' => 'resume_after_expiry'],
                $request->ip(),
                $request->userAgent()
            );
            $submission = $this->proctoringService->gradeAndFinalizeSubmission(
                $exam,
                $submission,
                $draftPayload,
                autoSubmitted: true,
                autoSubmitReason: 'time_expired'
            );
            $submission->merit_position = $this->resolveMeritPosition($submission, $exam);

            return response()->json([
                'already_submitted' => true,
                'auto_submitted' => true,
                'submission' => $submission->load(['answers.question', 'verifier:id,name']),
                'exam' => $exam->load(['courses:id,title', 'course:id,title']),
            ]);
        }

        // Apply student's persisted randomized question order & option order
        $questionsById = $allQuestions->keyBy('id');
        $orderedIds = is_array($submission->question_order) && ! empty($submission->question_order)
            ? $submission->question_order
            : $allQuestions->pluck('id')->toArray();

        $optionOrdersMap = is_array($submission->option_orders) ? $submission->option_orders : [];
        $deliveredQuestions = [];

        foreach ($orderedIds as $qId) {
            $q = $questionsById->get((int) $qId);
            if (! $q) {
                continue;
            }
            $qArr = $q->toArray();
            if (
                $exam->randomize_options
                && is_array($qArr['options'] ?? null)
                && ! empty($optionOrdersMap[(string) $q->id])
            ) {
                $optsById = collect($qArr['options'])->keyBy(fn ($o) => (string) ($o['id'] ?? ''));
                $shuffledOpts = [];
                foreach ($optionOrdersMap[(string) $q->id] as $optId) {
                    if ($optsById->has((string) $optId)) {
                        $shuffledOpts[] = $optsById->get((string) $optId);
                    }
                }
                // Append any newly added options not in saved map
                foreach ($qArr['options'] as $opt) {
                    $oid = (string) ($opt['id'] ?? '');
                    if (! in_array($oid, $optionOrdersMap[(string) $q->id], true)) {
                        $shuffledOpts[] = $opt;
                    }
                }
                $qArr['options'] = $shuffledOpts;
            }
            $deliveredQuestions[] = $qArr;
        }

        // Include any questions added after start
        foreach ($allQuestions as $q) {
            if (! in_array((int) $q->id, array_map('intval', $orderedIds), true)) {
                $deliveredQuestions[] = $q->toArray();
            }
        }

        return response()->json([
            'already_submitted' => false,
            'exam' => $exam->load(['courses:id,title', 'course:id,title']),
            'submission' => $submission,
            'questions' => $deliveredQuestions,
            'server_time' => now()->toIso8601String(),
            'expires_at' => $submission->expires_at?->toIso8601String(),
            'remaining_seconds' => $submission->getServerRemainingSeconds(),
            'draft_answers' => $submission->draft_answers ?? [],
            'security_config' => [
                'one_attempt_only' => ! $canRetake,
                'can_retake' => $canRetake,
                'require_phone_verification' => (bool) ($exam->require_phone_verification ?? false),
                'randomize_questions' => (bool) ($exam->randomize_questions ?? true),
                'randomize_options' => (bool) ($exam->randomize_options ?? true),
                'enforce_single_device' => (bool) ($exam->enforce_single_device ?? true),
                'detect_tab_switching' => (bool) ($exam->detect_tab_switching ?? true),
                'max_tab_switches' => (int) ($exam->max_tab_switches ?? 3),
                'require_admin_verification' => (bool) ($exam->require_admin_verification ?? false),
            ],
        ]);
    }

    /**
     * Server-side timer heartbeat, draft answer autosave, and single-device session guard.
     */
    public function studentHeartbeat(Request $request, Exam $exam): JsonResponse
    {
        ExamActivityLog::ensureAntiCheatingSchema();
        $user = $request->user();

        if (! $this->userHasExamAccess($user, $exam)) {
            return $this->enrollmentRequiredResponse();
        }

        $submission = ExamSubmission::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->where('status', ExamSubmission::STATUS_IN_PROGRESS)
            ->latest('id')
            ->first();

        if (! $submission) {
            $completed = ExamSubmission::where('exam_id', $exam->id)
                ->where('user_id', $user->id)
                ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
                ->latest('id')
                ->first();

            return response()->json([
                'expired' => true,
                'already_submitted' => (bool) $completed,
                'remaining_seconds' => 0,
                'server_time' => now()->toIso8601String(),
            ]);
        }

        // Persist draft answers for server-side auto-submit recovery
        if ($request->has('draft_answers') && is_array($request->input('draft_answers'))) {
            $submission->draft_answers = $request->input('draft_answers');
            $submission->saveQuietly();
        }

        // Check IP change during active exam
        if ($submission->start_ip && $request->ip() && $submission->start_ip !== $request->ip()) {
            $alreadyLoggedIp = ExamActivityLog::where('submission_id', $submission->id)
                ->where('event_type', 'ip_change')
                ->where('ip_address', $request->ip())
                ->exists();

            if (! $alreadyLoggedIp) {
                $this->proctoringService->logActivity(
                    $submission,
                    'ip_change',
                    ExamActivityLog::SEVERITY_MEDIUM,
                    ['start_ip' => $submission->start_ip, 'new_ip' => $request->ip()],
                    $request->ip(),
                    $request->userAgent()
                );
            }
        }

        // Check single-device token lock
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken && isset($currentToken->id) ? (string) $currentToken->id : null;
        if (
            $exam->enforce_single_device
            && $currentTokenId
            && $submission->exam_session_token
            && ! hash_equals($submission->exam_session_token, hash('sha256', $currentTokenId))
        ) {
            $this->proctoringService->logActivity(
                $submission,
                'multiple_device_detected',
                ExamActivityLog::SEVERITY_CRITICAL,
                ['reason' => 'Session token mismatch on heartbeat'],
                $request->ip(),
                $request->userAgent()
            );

            return response()->json([
                'device_conflict' => true,
                'message' => 'অন্য ডিভাইস থেকে লগইন শনাক্ত হয়েছে। এই ডিভাইসে পরীক্ষা বন্ধ করা হয়েছে।',
                'server_time' => now()->toIso8601String(),
            ], 409);
        }

        $remainingSeconds = $submission->getServerRemainingSeconds();

        // Auto-submit immediately on server if server-side timer expired!
        if ($remainingSeconds <= 0 && $submission->expires_at) {
            $draftPayload = $this->proctoringService->normalizeDraftAnswersToPayload($submission->draft_answers ?? []);
            $this->proctoringService->logActivity(
                $submission,
                'auto_submitted_timeout',
                ExamActivityLog::SEVERITY_LOW,
                ['source' => 'heartbeat_timeout'],
                $request->ip(),
                $request->userAgent()
            );
            $finalSub = $this->proctoringService->gradeAndFinalizeSubmission(
                $exam,
                $submission,
                $draftPayload,
                autoSubmitted: true,
                autoSubmitReason: 'time_expired'
            );
            $finalSub->load(['answers.question', 'exam:id,title,exam_type,total_marks,has_negative_marking,negative_marks,require_admin_verification']);
            $meritPosition = $this->resolveMeritPosition($finalSub, $exam);
            $finalSub->merit_position = $meritPosition;

            return response()->json([
                'expired' => true,
                'auto_submitted' => true,
                'remaining_seconds' => 0,
                'server_time' => now()->toIso8601String(),
                'submission' => $finalSub,
                'summary' => $this->buildSubmissionSummary($finalSub, $exam, $meritPosition),
            ]);
        }

        return response()->json([
            'expired' => false,
            'auto_submitted' => false,
            'server_time' => now()->toIso8601String(),
            'expires_at' => $submission->expires_at?->toIso8601String(),
            'remaining_seconds' => $remainingSeconds,
            'tab_switch_count' => (int) $submission->tab_switch_count,
            'max_tab_switches' => (int) ($exam->max_tab_switches ?? 3),
        ]);
    }

    /**
     * Log client-detected suspicious activity (tab switch, window blur, copy/paste, devtools, etc.)
     */
    public function studentLogActivity(Request $request, Exam $exam): JsonResponse
    {
        ExamActivityLog::ensureAntiCheatingSchema();
        $user = $request->user();

        if (! $this->userHasExamAccess($user, $exam)) {
            return $this->enrollmentRequiredResponse();
        }

        $validated = $request->validate([
            'event_type' => ['required', 'string', 'in:tab_switch,window_blur,copy_attempt,paste_attempt,context_menu,devtools_shortcut,fullscreen_exit'],
            'details' => ['nullable', 'array'],
        ]);

        $submission = ExamSubmission::where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->where('status', ExamSubmission::STATUS_IN_PROGRESS)
            ->latest('id')
            ->first();

        if (! $submission) {
            return response()->json([
                'logged' => false,
                'should_auto_submit' => false,
            ]);
        }

        $severityMap = [
            'tab_switch' => ExamActivityLog::SEVERITY_HIGH,
            'window_blur' => ExamActivityLog::SEVERITY_MEDIUM,
            'copy_attempt' => ExamActivityLog::SEVERITY_HIGH,
            'paste_attempt' => ExamActivityLog::SEVERITY_HIGH,
            'context_menu' => ExamActivityLog::SEVERITY_LOW,
            'devtools_shortcut' => ExamActivityLog::SEVERITY_CRITICAL,
            'fullscreen_exit' => ExamActivityLog::SEVERITY_MEDIUM,
        ];

        $severity = $severityMap[$validated['event_type']] ?? ExamActivityLog::SEVERITY_MEDIUM;

        $this->proctoringService->logActivity(
            $submission,
            $validated['event_type'],
            $severity,
            $validated['details'] ?? [],
            $request->ip(),
            $request->userAgent()
        );

        $submission->refresh();
        $maxSwitches = (int) ($exam->max_tab_switches ?? 3);
        $shouldAutoSubmit = (bool) $exam->detect_tab_switching
            && $maxSwitches > 0
            && $submission->tab_switch_count >= $maxSwitches;

        return response()->json([
            'logged' => true,
            'tab_switch_count' => (int) $submission->tab_switch_count,
            'suspicious_events_count' => (int) $submission->suspicious_events_count,
            'max_tab_switches' => $maxSwitches,
            'remaining_warnings' => $maxSwitches > 0 ? max(0, $maxSwitches - (int) $submission->tab_switch_count) : null,
            'should_auto_submit' => $shouldAutoSubmit,
            'is_flagged_suspicious' => (bool) $submission->is_flagged_suspicious,
        ]);
    }

    /**
     * Resolve merit position for display: returns null for disqualified submissions
     * and for practice-mode attempts on live exams.
     */
    protected function resolveMeritPosition(ExamSubmission $submission, Exam $exam): ?int
    {
        if ($submission->verification_status === ExamSubmission::VERIFICATION_DISQUALIFIED) {
            return null;
        }

        if ($exam->isLiveExam() && ($submission->attempt_type ?? ExamSubmission::ATTEMPT_PRACTICE) !== ExamSubmission::ATTEMPT_LIVE) {
            return null;
        }

        $pos = $submission->getMeritPosition();
        return $pos > 0 ? $pos : null;
    }

    /**
     * Build consistent student submission summary response.
     */
    protected function buildSubmissionSummary(ExamSubmission $submission, Exam $exam, ?int $meritPosition): array
    {
        return [
            'obtained_marks' => $submission->obtained_marks,
            'total_marks' => $submission->total_marks,
            'total_questions' => $submission->total_questions,
            'total_answered' => $submission->total_answered,
            'total_skipped' => $submission->total_skipped,
            'total_correct' => $submission->total_correct,
            'advanced_correct_count' => $submission->advanced_correct_count,
            'completion_time_seconds' => $submission->completion_time_seconds,
            'total_wrong' => $submission->total_wrong,
            'negative_marks_deducted' => $submission->negative_marks_deducted,
            'is_second_timer' => (bool) ($submission->is_second_timer ?? false),
            'second_timer_penalty' => (float) ($submission->second_timer_penalty ?? 0),
            'merit_position' => $meritPosition,
            'requires_teacher_grading' => $submission->status === ExamSubmission::STATUS_SUBMITTED,
            'auto_submitted' => (bool) $submission->auto_submitted,
            'auto_submit_reason' => $submission->auto_submit_reason,
            'tab_switch_count' => (int) ($submission->tab_switch_count ?? 0),
            'is_flagged_suspicious' => (bool) ($submission->is_flagged_suspicious ?? false),
            'verification_status' => $submission->verification_status ?? ExamSubmission::VERIFICATION_VERIFIED,
            'require_admin_verification' => (bool) ($exam->require_admin_verification ?? false),
            'can_retake' => $exam->allowsRetake(),
            'attempt_type' => $submission->attempt_type ?? ExamSubmission::ATTEMPT_PRACTICE,
            'counts_for_leaderboard' => $exam->isLiveExam() && ($submission->attempt_type ?? ExamSubmission::ATTEMPT_PRACTICE) === ExamSubmission::ATTEMPT_LIVE,
        ];
    }

    /**
     * Student submits exam answers (Auto-grade MCQs + Server Timer Guard + One Attempt Lock + Merit Calculation)
     */
    public function studentSubmitExam(Request $request, Exam $exam): JsonResponse
    {
        try {
            ExamQuestion::ensureMeritSchema();
            ExamActivityLog::ensureAntiCheatingSchema();
            ExamSetting::ensureSchema();
            $user = $request->user();

            if (! $this->userHasExamAccess($user, $exam)) {
                return $this->enrollmentRequiredResponse();
            }

            $validated = $request->validate([
                'submission_id' => ['nullable', 'integer'],
                'candidate_type' => ['nullable', 'in:first_timer,second_timer'],
                'answers' => ['present', 'array'],
                'answers.*.question_id' => ['required', 'integer', 'exists:exam_questions,id'],
                'answers.*.student_answer' => ['nullable'],
                'answers.*.attachments' => ['nullable', 'array'],
                'auto_submitted' => ['nullable', 'boolean'],
                'auto_submit_reason' => ['nullable', 'string', 'max:60'],
            ]);

            $canRetake = $exam->allowsRetake();

            // One Account, One Attempt guard (only when retake is NOT allowed)
            if (! $canRetake) {
                $alreadyFinalized = ExamSubmission::where('exam_id', $exam->id)
                    ->where('user_id', $user->id)
                    ->whereIn('status', [ExamSubmission::STATUS_SUBMITTED, ExamSubmission::STATUS_EVALUATED])
                    ->latest('id')
                    ->first();

                if ($alreadyFinalized) {
                    $meritPosition = $this->resolveMeritPosition($alreadyFinalized, $exam);
                    $alreadyFinalized->merit_position = $meritPosition;

                    return response()->json([
                        'message' => 'Exam already submitted. Only one attempt per account is allowed.',
                        'already_submitted' => true,
                        'submission' => $alreadyFinalized->load('answers.question'),
                        'summary' => $this->buildSubmissionSummary($alreadyFinalized, $exam, $meritPosition),
                    ]);
                }
            }

            // Double-submit guard when submission_id is supplied for an already finalized attempt
            if (! empty($validated['submission_id'])) {
                $targetedSub = ExamSubmission::where('id', (int) $validated['submission_id'])
                    ->where('exam_id', $exam->id)
                    ->where('user_id', $user->id)
                    ->first();

                if ($targetedSub && $targetedSub->status !== ExamSubmission::STATUS_IN_PROGRESS) {
                    $meritPosition = $this->resolveMeritPosition($targetedSub, $exam);
                    $targetedSub->merit_position = $meritPosition;

                    return response()->json([
                        'message' => 'This exam attempt was already submitted.',
                        'already_submitted' => true,
                        'submission' => $targetedSub->load('answers.question'),
                        'summary' => $this->buildSubmissionSummary($targetedSub, $exam, $meritPosition),
                    ]);
                }
            }

            $submission = ExamSubmission::where('exam_id', $exam->id)
                ->where('user_id', $user->id)
                ->where('status', ExamSubmission::STATUS_IN_PROGRESS)
                ->when(! empty($validated['submission_id']), fn($q) => $q->where('id', (int) $validated['submission_id']))
                ->latest('id')
                ->first();

            if (! $submission) {
                $startedAt = now();
                $isSecondTimerFallback = (bool) $exam->enable_second_timer_deduction
                    && (($validated['candidate_type'] ?? null) === 'second_timer');
                $penaltyFallback = $isSecondTimerFallback
                    ? max(0.0, (float) ExamSetting::current()->second_timer_penalty_marks)
                    : 0.0;
                $submission = ExamSubmission::create([
                    'exam_id' => $exam->id,
                    'user_id' => $user->id,
                    'started_at' => $startedAt,
                    'expires_at' => $this->proctoringService->calculateServerExpiresAt($exam, $startedAt),
                    'total_marks' => $exam->total_marks,
                    'is_second_timer' => $isSecondTimerFallback,
                    'second_timer_penalty' => $penaltyFallback,
                    'status' => ExamSubmission::STATUS_IN_PROGRESS,
                    'attempt_type' => $exam->effective_type === Exam::TYPE_LIVE
                        ? ExamSubmission::ATTEMPT_LIVE
                        : ExamSubmission::ATTEMPT_PRACTICE,
                    'start_ip' => $request->ip(),
                    'start_user_agent' => substr((string) ($request->userAgent() ?: ''), 0, 500),
                ]);
            }

            $autoSubmitted = (bool) ($validated['auto_submitted'] ?? false);
            $autoSubmitReason = $validated['auto_submit_reason'] ?? null;

            // Server-side timer integrity check (allow 15s network grace for legitimate auto-submit in flight)
            $answersToGrade = $validated['answers'];
            if ($submission->isServerTimeExpired(15)) {
                $this->proctoringService->logActivity(
                    $submission,
                    'late_submit_blocked',
                    ExamActivityLog::SEVERITY_HIGH,
                    [
                        'expires_at' => $submission->expires_at?->toIso8601String(),
                        'attempted_at' => now()->toIso8601String(),
                    ],
                    $request->ip(),
                    $request->userAgent()
                );
                $autoSubmitted = true;
                $autoSubmitReason = $autoSubmitReason ?: 'time_expired';

                // If server already captured draft answers before expiry, prefer authoritative server drafts
                if (! empty($submission->draft_answers)) {
                    $answersToGrade = $this->proctoringService->normalizeDraftAnswersToPayload($submission->draft_answers);
                }
            }

            if ($autoSubmitted && $autoSubmitReason === 'tab_switch_limit') {
                $this->proctoringService->logActivity(
                    $submission,
                    'auto_submitted_tab_limit',
                    ExamActivityLog::SEVERITY_HIGH,
                    ['tab_switch_count' => $submission->tab_switch_count],
                    $request->ip(),
                    $request->userAgent()
                );
            }

            $submission = $this->proctoringService->gradeAndFinalizeSubmission(
                $exam,
                $submission,
                $answersToGrade,
                autoSubmitted: $autoSubmitted,
                autoSubmitReason: $autoSubmitReason
            );

            $submission->load(['answers.question', 'exam:id,title,exam_type,total_marks,has_negative_marking,negative_marks,require_admin_verification']);
            $meritPosition = $this->resolveMeritPosition($submission, $exam);
            $submission->merit_position = $meritPosition;

            return response()->json([
                'message' => $autoSubmitted
                    ? 'নির্ধারিত সময়/নিয়ম অনুযায়ী আপনার পরীক্ষা স্বয়ংক্রিয়ভাবে জমা দেওয়া হয়েছে।'
                    : 'Exam submitted successfully!',
                'submission' => $submission,
                'summary' => $this->buildSubmissionSummary($submission, $exam, $meritPosition),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Exam Submit Exception: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'পরীক্ষার উত্তর সাবমিট করার সময় সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন। (' . $e->getMessage() . ')',
            ], 500);
        }
    }

    /**
     * Upload photo or PDF for written paper answer
     */
    public function uploadAnswerAttachment(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:25600', 'mimes:jpg,jpeg,png,webp,pdf'],
        ]);

        $file = $request->file('file');
        $fileName = Str::uuid() . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs('exam_answers', $fileName, 'public');

        return response()->json([
            'url' => Storage::url($path),
            'file_name' => $file->getClientOriginalName(),
            'file_type' => in_array($file->getClientOriginalExtension(), ['pdf']) ? 'pdf' : 'image',
        ]);
    }
}
