<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class ExamSubmission extends Model
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_EVALUATED = 'evaluated';

    public const VERIFICATION_PENDING = 'pending';
    public const VERIFICATION_VERIFIED = 'verified';
    public const VERIFICATION_FLAGGED = 'flagged';
    public const VERIFICATION_DISQUALIFIED = 'disqualified';

    public const ATTEMPT_LIVE = 'live';
    public const ATTEMPT_PRACTICE = 'practice';

    protected $attributes = [
        'attempt_type' => self::ATTEMPT_PRACTICE,
    ];

    protected $fillable = [
        'exam_id',
        'user_id',
        'started_at',
        'expires_at',
        'submitted_at',
        'completion_time_seconds',
        'question_order',
        'option_orders',
        'draft_answers',
        'total_marks',
        'obtained_marks',
        'total_questions',
        'total_answered',
        'total_skipped',
        'total_correct',
        'advanced_correct_count',
        'total_wrong',
        'negative_marks_deducted',
        'is_second_timer',
        'second_timer_penalty',
        'status',
        'attempt_type',
        'auto_submitted',
        'auto_submit_reason',
        'exam_session_token',
        'start_ip',
        'start_user_agent',
        'tab_switch_count',
        'suspicious_events_count',
        'is_flagged_suspicious',
        'verification_status',
        'verified_by',
        'verified_at',
        'verification_notes',
        'evaluated_by',
        'evaluation_notes',
        'evaluated_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'expires_at' => 'datetime',
        'submitted_at' => 'datetime',
        'evaluated_at' => 'datetime',
        'verified_at' => 'datetime',
        'completion_time_seconds' => 'integer',
        'question_order' => 'array',
        'option_orders' => 'array',
        'draft_answers' => 'array',
        'total_marks' => 'float',
        'obtained_marks' => 'float',
        'total_questions' => 'integer',
        'total_answered' => 'integer',
        'total_skipped' => 'integer',
        'total_correct' => 'integer',
        'advanced_correct_count' => 'integer',
        'total_wrong' => 'integer',
        'negative_marks_deducted' => 'float',
        'is_second_timer' => 'boolean',
        'second_timer_penalty' => 'float',
        'auto_submitted' => 'boolean',
        'tab_switch_count' => 'integer',
        'suspicious_events_count' => 'integer',
        'is_flagged_suspicious' => 'boolean',
    ];

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluated_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ExamSubmissionAnswer::class, 'submission_id');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ExamActivityLog::class, 'submission_id')->orderByDesc('occurred_at');
    }

    /**
     * Scope applying the 4-step Merit Ranking Policy:
     * 01. Highest Net Score (obtained_marks DESC, after negative marking)
     * 02. Highest Number of Correct Answers (total_correct DESC)
     * 03. Highest Number of Correct Answers in Advanced Questions (advanced_correct_count DESC)
     * 04. Shortest Exam Completion Time (completion_time_seconds ASC)
     * Final deterministic tie-breaker: submitted_at ASC, id ASC
     */
    public function scopeOrderByMerit(Builder $query): Builder
    {
        return $query
            ->orderByDesc('obtained_marks')
            ->orderByDesc('total_correct')
            ->orderByDesc('advanced_correct_count')
            ->orderByRaw('COALESCE(completion_time_seconds, 2147483647) ASC')
            ->orderBy('submitted_at', 'asc')
            ->orderBy('id', 'asc');
    }

    /**
     * Remaining seconds computed strictly from server clock and expires_at.
     */
    public function getServerRemainingSeconds(): int
    {
        if ($this->expires_at) {
            return max(0, (int) now()->diffInSeconds($this->expires_at, false));
        }

        if ($this->started_at && $this->exam) {
            $deadline = $this->started_at->copy()->addMinutes(max(1, (int) $this->exam->duration_minutes));
            if (
                $this->exam->isLiveExam()
                && $this->exam->end_time
                && $this->exam->end_time->gt($this->started_at)
                && $this->exam->end_time->lt($deadline)
            ) {
                $deadline = $this->exam->end_time->copy();
            }
            return max(0, (int) now()->diffInSeconds($deadline, false));
        }

        return 0;
    }

    public function isServerTimeExpired(int $graceSeconds = 0): bool
    {
        if (! $this->expires_at) {
            return false;
        }
        return now()->gt($this->expires_at->copy()->addSeconds($graceSeconds));
    }

    /**
     * Effective completion time in seconds (falls back to started_at -> submitted_at difference).
     */
    public function getEffectiveCompletionTimeSeconds(): ?int
    {
        if ($this->completion_time_seconds !== null) {
            return max(0, (int) $this->completion_time_seconds);
        }

        if ($this->started_at && $this->submitted_at) {
            return max(0, (int) $this->started_at->diffInSeconds($this->submitted_at, false));
        }

        return null;
    }

    /**
     * Build a complete [submission_id => rank] map for an exam following the 4-step Merit Ranking Policy.
     * Automatically excludes disqualified submissions and practice attempts on live exams.
     */
    public static function getMeritRankMap(int $examId): array
    {
        return \Illuminate\Support\Facades\Cache::remember("exam_merit_map_{$examId}_v1", 15, function () use ($examId) {
            $exam = Exam::select('id', 'exam_type')->find($examId);
            $query = DB::table('exam_submissions')
                ->where('exam_id', $examId)
                ->whereIn('status', [self::STATUS_SUBMITTED, self::STATUS_EVALUATED])
                ->where(function ($q) {
                    $q->whereNull('verification_status')
                      ->orWhere('verification_status', '!=', self::VERIFICATION_DISQUALIFIED);
                });

            if ($exam && $exam->isLiveExam()) {
                $query->where('attempt_type', self::ATTEMPT_LIVE);
            }

            $orderedIds = $query
                ->orderByDesc('obtained_marks')
                ->orderByDesc('total_correct')
                ->orderByDesc('advanced_correct_count')
                ->orderByRaw('COALESCE(completion_time_seconds, 2147483647) ASC')
                ->orderBy('submitted_at', 'asc')
                ->orderBy('id', 'asc')
                ->pluck('id');

            $rankMap = [];
            foreach ($orderedIds as $index => $submissionId) {
                $rankMap[(int) $submissionId] = $index + 1;
            }

            return $rankMap;
        });
    }

    /**
     * Calculate student's merit position in O(1) memory using a single SQL COUNT(*) query.
     * Returns 0 if disqualified or if it is a practice-mode attempt on a live exam.
     */
    public function getMeritPosition(): int
    {
        if ($this->verification_status === self::VERIFICATION_DISQUALIFIED) {
            return 0;
        }

        if ($this->exam && $this->exam->isLiveExam() && ($this->attempt_type ?? self::ATTEMPT_PRACTICE) !== self::ATTEMPT_LIVE) {
            return 0;
        }

        $marks = (float) $this->obtained_marks;
        $correct = (int) $this->total_correct;
        $adv = (int) ($this->advanced_correct_count ?? 0);
        $time = (int) ($this->completion_time_seconds ?? 2147483647);
        $submittedAt = $this->submitted_at ? $this->submitted_at->format('Y-m-d H:i:s') : '9999-12-31 23:59:59';
        $id = (int) $this->id;

        $query = DB::table('exam_submissions')
            ->where('exam_id', $this->exam_id)
            ->whereIn('status', [self::STATUS_SUBMITTED, self::STATUS_EVALUATED])
            ->where(function ($q) {
                $q->whereNull('verification_status')
                  ->orWhere('verification_status', '!=', self::VERIFICATION_DISQUALIFIED);
            });

        if ($this->exam && $this->exam->isLiveExam()) {
            $query->where('attempt_type', self::ATTEMPT_LIVE);
        }

        $aheadCount = $query->where(function ($q) use ($marks, $correct, $adv, $time, $submittedAt, $id) {
            $q->where('obtained_marks', '>', $marks)
              ->orWhere(function ($q2) use ($marks, $correct, $adv, $time, $submittedAt, $id) {
                  $q2->where('obtained_marks', '=', $marks)
                     ->where(function ($q3) use ($correct, $adv, $time, $submittedAt, $id) {
                         $q3->where('total_correct', '>', $correct)
                            ->orWhere(function ($q4) use ($correct, $adv, $time, $submittedAt, $id) {
                                $q4->where('total_correct', '=', $correct)
                                   ->where(function ($q5) use ($adv, $time, $submittedAt, $id) {
                                       $q5->where('advanced_correct_count', '>', $adv)
                                          ->orWhere(function ($q6) use ($adv, $time, $submittedAt, $id) {
                                              $q6->where('advanced_correct_count', '=', $adv)
                                                 ->where(function ($q7) use ($time, $submittedAt, $id) {
                                                     $q7->whereRaw('COALESCE(completion_time_seconds, 2147483647) < ?', [$time])
                                                        ->orWhere(function ($q8) use ($time, $submittedAt, $id) {
                                                            $q8->whereRaw('COALESCE(completion_time_seconds, 2147483647) = ?', [$time])
                                                               ->where(function ($q9) use ($submittedAt, $id) {
                                                                   $q9->where('submitted_at', '<', $submittedAt)
                                                                      ->orWhere(function ($q10) use ($submittedAt, $id) {
                                                                          $q10->where('submitted_at', '=', $submittedAt)
                                                                              ->where('id', '<', $id);
                                                                      });
                                                               });
                                                        });
                                                 });
                                          });
                                   });
                            });
                     });
              });
        })->count();

        return $aheadCount + 1;
    }

    /**
     * Recalculate advanced_correct_count for all submissions of an exam
     * (used whenever advanced question flags are updated in Exam Builder).
     */
    public static function recalculateAdvancedCountsForExam(int $examId): void
    {
        ExamQuestion::ensureMeritSchema();

        $advancedQuestionIds = ExamQuestion::where('exam_id', $examId)
            ->where('is_advanced', true)
            ->pluck('id')
            ->toArray();

        if (empty($advancedQuestionIds)) {
            static::where('exam_id', $examId)->update(['advanced_correct_count' => 0]);
            return;
        }

        $countsBySubmission = ExamSubmissionAnswer::query()
            ->join('exam_submissions', 'exam_submissions.id', '=', 'exam_submission_answers.submission_id')
            ->where('exam_submissions.exam_id', $examId)
            ->whereIn('exam_submission_answers.question_id', $advancedQuestionIds)
            ->where('exam_submission_answers.is_correct', true)
            ->groupBy('exam_submission_answers.submission_id')
            ->select('exam_submission_answers.submission_id', DB::raw('COUNT(*) as adv_count'))
            ->pluck('adv_count', 'submission_id');

        $submissionIds = static::where('exam_id', $examId)->pluck('id');
        foreach ($submissionIds as $subId) {
            $advCount = (int) ($countsBySubmission[$subId] ?? 0);
            static::where('id', $subId)->update(['advanced_correct_count' => $advCount]);
        }
    }
}
