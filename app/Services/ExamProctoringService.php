<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\ExamActivityLog;
use App\Models\ExamQuestion;
use App\Models\ExamSubmission;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ExamProctoringService
{
    /**
     * Cryptographically secure Fisher-Yates shuffle.
     *
     * @param  array<int, mixed>  $items
     * @return array<int, mixed>
     */
    public function secureShuffle(array $items): array
    {
        $list = array_values($items);
        $count = count($list);
        for ($i = $count - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
        }
        return $list;
    }

    /**
     * Compute authoritative server-side deadline for an exam attempt.
     */
    public function calculateServerExpiresAt(Exam $exam, Carbon $startedAt): Carbon
    {
        $durationMinutes = max(1, (int) ($exam->duration_minutes ?: 30));
        $deadline = $startedAt->copy()->addMinutes($durationMinutes);

        if (
            $exam->isLiveExam()
            && $exam->end_time
            && $exam->end_time->gt($startedAt)
            && $exam->end_time->lt($deadline)
        ) {
            $deadline = $exam->end_time->copy();
        }

        return $deadline;
    }

    /**
     * Log a suspicious or proctoring activity event and update submission counters/flags.
     */
    public function logActivity(
        ExamSubmission $submission,
        string $eventType,
        string $severity = ExamActivityLog::SEVERITY_MEDIUM,
        array $details = [],
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): ExamActivityLog {
        ExamActivityLog::ensureAntiCheatingSchema();

        $log = ExamActivityLog::create([
            'exam_id' => $submission->exam_id,
            'submission_id' => $submission->id,
            'user_id' => $submission->user_id,
            'event_type' => $eventType,
            'severity' => $severity,
            'details' => $details,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent ? substr($userAgent, 0, 500) : null,
            'occurred_at' => now(),
        ]);

        $isTabSwitch = in_array($eventType, ['tab_switch', 'window_blur'], true);
        if ($isTabSwitch) {
            $submission->increment('tab_switch_count');
        }
        $submission->increment('suspicious_events_count');
        $submission->refresh();

        $shouldFlag = in_array($severity, [ExamActivityLog::SEVERITY_HIGH, ExamActivityLog::SEVERITY_CRITICAL], true)
            || $submission->tab_switch_count >= 2
            || $submission->suspicious_events_count >= 3;

        if ($shouldFlag && ! $submission->is_flagged_suspicious) {
            $submission->update(['is_flagged_suspicious' => true]);
        }

        return $log;
    }

    /**
     * Grade and finalize a submission authoritatively on the server.
     * Supports both manual submit and automatic server-side submit (timer expiry / tab-switch limit).
     *
     * @param  array<int, array<string, mixed>>  $answersPayload
     */
    public function gradeAndFinalizeSubmission(
        Exam $exam,
        ExamSubmission $submission,
        array $answersPayload,
        bool $autoSubmitted = false,
        ?string $autoSubmitReason = null
    ): ExamSubmission {
        ExamQuestion::ensureMeritSchema();
        ExamActivityLog::ensureAntiCheatingSchema();

        $allQuestions = $exam->questions()->get()->keyBy('id');

        $totalQuestions = $allQuestions->count();
        $totalAnswered = 0;
        $totalSkipped = 0;
        $totalCorrect = 0;
        $advancedCorrectCount = 0;
        $totalWrong = 0;
        $negativeDeduction = 0.0;
        $autoMarksObtained = 0.0;
        $hasWrittenPaper = false;

        $answersData = collect($answersPayload)->keyBy('question_id');

        DB::transaction(function () use (
            $allQuestions,
            $totalQuestions,
            $answersData,
            $submission,
            $exam,
            $autoSubmitted,
            $autoSubmitReason,
            &$totalAnswered,
            &$totalSkipped,
            &$totalCorrect,
            &$advancedCorrectCount,
            &$totalWrong,
            &$negativeDeduction,
            &$autoMarksObtained,
            &$hasWrittenPaper
        ) {
            $submission->answers()->delete();

            foreach ($allQuestions as $qId => $question) {
                $ansInput = $answersData->get($qId);
                $studentAnswer = $ansInput['student_answer'] ?? null;
                $attachments = is_array($ansInput['attachments'] ?? null) ? $ansInput['attachments'] : [];

                if ($question->question_type === ExamQuestion::TYPE_WRITTEN_PAPER) {
                    $hasWrittenPaper = true;
                    $isAnswered = ! empty($attachments) || ! empty($studentAnswer);

                    if ($isAnswered) {
                        $totalAnswered++;
                    } else {
                        $totalSkipped++;
                    }

                    $submission->answers()->create([
                        'question_id' => $question->id,
                        'student_answer' => is_array($studentAnswer) ? $studentAnswer : ($studentAnswer ? [$studentAnswer] : []),
                        'attachments' => $attachments,
                        'is_correct' => null,
                        'marks_obtained' => 0,
                    ]);
                } elseif ($question->question_type === ExamQuestion::TYPE_FILL_BLANKS) {
                    $rawAnswer = is_array($studentAnswer) ? ($studentAnswer[0] ?? '') : (string) $studentAnswer;
                    $studentClean = strtolower(trim((string) $rawAnswer));

                    $correctCleanList = collect($question->correct_answers ?? [])
                        ->map(fn ($v) => strtolower(trim((string) $v)))
                        ->filter(fn ($v) => $v !== '')
                        ->values()
                        ->toArray();

                    if ($studentClean === '') {
                        $totalSkipped++;
                        $submission->answers()->create([
                            'question_id' => $question->id,
                            'student_answer' => [],
                            'is_correct' => false,
                            'marks_obtained' => 0,
                        ]);
                    } else {
                        $totalAnswered++;
                        $isCorrect = in_array($studentClean, $correctCleanList, true);

                        if ($isCorrect) {
                            $totalCorrect++;
                            if ($question->is_advanced) {
                                $advancedCorrectCount++;
                            }
                            $marksForThis = (float) $question->marks;
                            $autoMarksObtained += $marksForThis;
                            $submission->answers()->create([
                                'question_id' => $question->id,
                                'student_answer' => [$rawAnswer],
                                'is_correct' => true,
                                'marks_obtained' => $marksForThis,
                            ]);
                        } else {
                            $totalWrong++;
                            $negMark = ($question->negative_marks !== null && $question->negative_marks > 0)
                                ? (float) $question->negative_marks
                                : (($exam->has_negative_marking && $exam->negative_marks > 0) ? (float) $exam->negative_marks : 0);
                            if ($negMark > 0) {
                                $negativeDeduction += $negMark;
                            }

                            $submission->answers()->create([
                                'question_id' => $question->id,
                                'student_answer' => [$rawAnswer],
                                'is_correct' => false,
                                'marks_obtained' => 0,
                            ]);
                        }
                    }
                } else {
                    $correctAnswers = collect($question->correct_answers ?? [])->map(fn ($v) => (string) $v)->sort()->values()->toArray();
                    $selectedAnswers = is_array($studentAnswer)
                        ? collect($studentAnswer)->map(fn ($v) => (string) $v)->sort()->values()->toArray()
                        : ($studentAnswer !== null && $studentAnswer !== '' ? [(string) $studentAnswer] : []);

                    if (empty($selectedAnswers)) {
                        $totalSkipped++;
                        $submission->answers()->create([
                            'question_id' => $question->id,
                            'student_answer' => [],
                            'is_correct' => false,
                            'marks_obtained' => 0,
                        ]);
                    } else {
                        $totalAnswered++;
                        $isCorrect = ($selectedAnswers === $correctAnswers);

                        if ($isCorrect) {
                            $totalCorrect++;
                            if ($question->is_advanced) {
                                $advancedCorrectCount++;
                            }
                            $marksForThis = (float) $question->marks;
                            $autoMarksObtained += $marksForThis;
                            $submission->answers()->create([
                                'question_id' => $question->id,
                                'student_answer' => $selectedAnswers,
                                'is_correct' => true,
                                'marks_obtained' => $marksForThis,
                            ]);
                        } else {
                            $totalWrong++;
                            $negMark = ($question->negative_marks !== null && $question->negative_marks > 0)
                                ? (float) $question->negative_marks
                                : (($exam->has_negative_marking && $exam->negative_marks > 0) ? (float) $exam->negative_marks : 0);
                            if ($negMark > 0) {
                                $negativeDeduction += $negMark;
                            }

                            $submission->answers()->create([
                                'question_id' => $question->id,
                                'student_answer' => $selectedAnswers,
                                'is_correct' => false,
                                'marks_obtained' => 0,
                            ]);
                        }
                    }
                }
            }

            $secondTimerPenalty = ($exam->enable_second_timer_deduction && $submission->is_second_timer)
                ? max(0.0, (float) ($submission->second_timer_penalty ?? 0))
                : 0.0;

            $finalObtained = round($autoMarksObtained - $negativeDeduction - $secondTimerPenalty, 2);
            $status = $hasWrittenPaper ? ExamSubmission::STATUS_SUBMITTED : ExamSubmission::STATUS_EVALUATED;

            $submittedAt = now();
            // Cap submitted_at to expires_at if server timer already expired
            if ($submission->expires_at && $submittedAt->gt($submission->expires_at)) {
                $submittedAt = $submission->expires_at->copy();
            }

            $completionTimeSeconds = $submission->started_at
                ? max(0, (int) $submission->started_at->diffInSeconds($submittedAt, false))
                : 0;

            $requiresReview = (bool) $exam->require_admin_verification || (bool) $submission->is_flagged_suspicious;
            $verificationStatus = $requiresReview
                ? ExamSubmission::VERIFICATION_PENDING
                : ExamSubmission::VERIFICATION_VERIFIED;

            $submission->update([
                'submitted_at' => $submittedAt,
                'completion_time_seconds' => $completionTimeSeconds,
                'total_marks' => $exam->total_marks,
                'obtained_marks' => $finalObtained,
                'total_questions' => $totalQuestions,
                'total_answered' => $totalAnswered,
                'total_skipped' => $totalSkipped,
                'total_correct' => $totalCorrect,
                'advanced_correct_count' => $advancedCorrectCount,
                'total_wrong' => $totalWrong,
                'negative_marks_deducted' => $negativeDeduction,
                'status' => $status,
                'auto_submitted' => $autoSubmitted,
                'auto_submit_reason' => $autoSubmitReason,
                'verification_status' => $verificationStatus,
                'evaluated_at' => $hasWrittenPaper ? null : $submittedAt,
            ]);
        });

        return $submission->fresh();
    }

    /**
     * Automatically submit and grade all expired in-progress exam submissions using their saved draft_answers.
     */
    public function autoSubmitExpiredSubmissions(?int $examId = null): int
    {
        ExamActivityLog::ensureAntiCheatingSchema();

        $query = ExamSubmission::where('status', ExamSubmission::STATUS_IN_PROGRESS)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->with('exam');

        if ($examId !== null) {
            $query->where('exam_id', $examId);
        }

        $expiredList = $query->get();
        $count = 0;

        foreach ($expiredList as $submission) {
            if (! $submission->exam) {
                continue;
            }

            $draftPayload = $this->normalizeDraftAnswersToPayload($submission->draft_answers ?? []);

            $this->logActivity(
                $submission,
                'auto_submitted_timeout',
                ExamActivityLog::SEVERITY_LOW,
                ['expires_at' => $submission->expires_at?->toIso8601String()],
                $submission->start_ip,
                $submission->start_user_agent
            );

            $this->gradeAndFinalizeSubmission(
                $submission->exam,
                $submission,
                $draftPayload,
                autoSubmitted: true,
                autoSubmitReason: 'time_expired'
            );

            $count++;
        }

        return $count;
    }

    /**
     * Convert stored draft_answers (keyed by question_id or array of answer objects) into grading payload format.
     */
    public function normalizeDraftAnswersToPayload(array $draftAnswers): array
    {
        $payload = [];
        foreach ($draftAnswers as $key => $item) {
            if (is_array($item) && isset($item['question_id'])) {
                $payload[] = $item;
            } elseif (is_numeric($key) && is_array($item)) {
                $payload[] = [
                    'question_id' => (int) $key,
                    'student_answer' => $item['student_answer'] ?? [],
                    'attachments' => $item['attachments'] ?? [],
                ];
            }
        }
        return $payload;
    }
}
