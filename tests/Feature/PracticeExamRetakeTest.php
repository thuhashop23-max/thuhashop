<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PracticeExamRetakeTest extends TestCase
{
    use RefreshDatabase;

    protected function createPracticeExamWithQuestions(User $admin, array $overrides = []): array
    {
        $course = Course::create([
            'instructor_id' => $admin->id,
            'title' => 'Practice Course ' . rand(100, 9999),
            'slug' => 'practice-course-' . rand(100, 9999),
            'price' => 0,
            'is_free' => true,
            'status' => Course::STATUS_PUBLISHED,
        ]);

        $exam = Exam::create(array_merge([
            'created_by' => $admin->id,
            'course_id' => $course->id,
            'title' => 'Practice Model Test',
            'slug' => 'practice-model-test-' . rand(1000, 9999),
            'exam_type' => Exam::TYPE_PRACTICE,
            'duration_minutes' => 20,
            'status' => Exam::STATUS_PUBLISHED,
        ], $overrides));

        $questions = [];
        for ($i = 1; $i <= 5; $i++) {
            $questions[] = ExamQuestion::create([
                'exam_id' => $exam->id,
                'question_text' => "Practice Question #{$i}",
                'question_type' => ExamQuestion::TYPE_SINGLE_CHOICE,
                'marks' => 2,
                'order' => $i,
                'options' => [
                    ['id' => '1', 'text' => 'Option A'],
                    ['id' => '2', 'text' => 'Option B'],
                ],
                'correct_answers' => ['1'],
            ]);
        }
        $exam->recalculateTotalMarks();
        $exam->courses()->sync([$course->id]);

        return [$exam->fresh(), $questions, $course];
    }

    public function test_practice_exam_defaults_to_retakeable_and_allows_multiple_attempts(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000001']);
        $student = User::factory()->create(['role' => User::ROLE_STUDENT, 'phone' => '01711111111']);

        // Creating via Exam API without explicit one_attempt_only defaults to false for practice
        Sanctum::actingAs($admin);
        $createPracticeRes = $this->postJson('/api/exams', [
            'title' => 'API Created Practice Exam',
            'exam_type' => 'practice',
            'duration_minutes' => 15,
        ])->assertCreated();
        $this->assertFalse((bool) $createPracticeRes->json('data.one_attempt_only'));
        $this->assertTrue((bool) $createPracticeRes->json('data.can_retake'));

        // Creating live exam via API defaults one_attempt_only to true
        $createLiveRes = $this->postJson('/api/exams', [
            'title' => 'API Created Live Exam',
            'exam_type' => 'live',
            'duration_minutes' => 15,
            'start_time' => now()->subMinutes(5)->toIso8601String(),
            'end_time' => now()->addHours(1)->toIso8601String(),
        ])->assertCreated();
        $this->assertTrue((bool) $createLiveRes->json('data.one_attempt_only'));
        $this->assertFalse((bool) $createLiveRes->json('data.can_retake'));

        [$exam, $questions, $course] = $this->createPracticeExamWithQuestions($admin);
        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
        ]);
        $this->assertFalse((bool) $exam->one_attempt_only);
        $this->assertTrue($exam->allowsRetake());

        Sanctum::actingAs($student);

        // Attempt 1: answer 2 out of 5 correctly (4/10 marks)
        $start1 = $this->getJson("/api/student/exams/{$exam->id}/start")->assertOk();
        $start1->assertJsonPath('already_submitted', false)
            ->assertJsonPath('security_config.can_retake', true)
            ->assertJsonPath('security_config.one_attempt_only', false);
        $sub1Id = $start1->json('submission.id');

        $attempt1Answers = array_map(
            fn ($q, $idx) => ['question_id' => $q->id, 'student_answer' => [$idx < 2 ? '1' : '2']],
            $questions,
            array_keys($questions)
        );
        $submit1 = $this->postJson("/api/student/exams/{$exam->id}/submit", [
            'submission_id' => $sub1Id,
            'answers' => $attempt1Answers,
        ])->assertOk();
        $submit1->assertJsonPath('summary.obtained_marks', 4)
            ->assertJsonPath('summary.can_retake', true);

        // Double-submit of same submission_id does not create a phantom duplicate
        $dupSubmit = $this->postJson("/api/student/exams/{$exam->id}/submit", [
            'submission_id' => $sub1Id,
            'answers' => $attempt1Answers,
        ])->assertOk();
        $dupSubmit->assertJsonPath('already_submitted', true);

        // Attempt 2 (Retake): /start creates a brand-new in-progress submission
        $start2 = $this->getJson("/api/student/exams/{$exam->id}/start")->assertOk();
        $start2->assertJsonPath('already_submitted', false);
        $sub2Id = $start2->json('submission.id');
        $this->assertNotSame($sub1Id, $sub2Id);

        // Answer all 5 correctly (10/10 marks)
        $attempt2Answers = array_map(
            fn ($q) => ['question_id' => $q->id, 'student_answer' => ['1']],
            $questions
        );
        $submit2 = $this->postJson("/api/student/exams/{$exam->id}/submit", [
            'submission_id' => $sub2Id,
            'answers' => $attempt2Answers,
        ])->assertOk();
        $submit2->assertJsonPath('summary.obtained_marks', 10)
            ->assertJsonPath('summary.can_retake', true);

        $this->assertSame(
            2,
            ExamSubmission::where('exam_id', $exam->id)->where('user_id', $student->id)->count()
        );

        // Available exams lists latest score (10), attempts_count = 2, can_retake = true
        $avail = $this->getJson('/api/student/exams/available')->assertOk();
        $availExam = collect($avail->json('exams'))->firstWhere('id', $exam->id);
        $this->assertNotNull($availExam);
        $this->assertTrue($availExam['can_retake']);
        $this->assertTrue($availExam['has_submitted']);
        $this->assertSame(2, $availExam['attempts_count']);
        $this->assertEquals(10.0, (float) $availExam['submission']['obtained_marks']);
    }

    public function test_expired_live_exam_transitions_to_practice_mode_and_allows_retake(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000002']);
        $student = User::factory()->create(['role' => User::ROLE_STUDENT, 'phone' => '01722222222']);

        [$liveExam, $questions, $course] = $this->createPracticeExamWithQuestions($admin, [
            'title' => 'Live Exam Transitioning To Practice',
            'exam_type' => Exam::TYPE_LIVE,
            'one_attempt_only' => true,
            'start_time' => now()->subMinutes(10),
            'end_time' => now()->addMinutes(30),
        ]);
        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($student);

        // Take while live
        $this->getJson("/api/student/exams/{$liveExam->id}/start")->assertOk()
            ->assertJsonPath('already_submitted', false)
            ->assertJsonPath('security_config.can_retake', false);

        $answers = array_map(fn ($q) => ['question_id' => $q->id, 'student_answer' => ['1']], $questions);
        $this->postJson("/api/student/exams/{$liveExam->id}/submit", ['answers' => $answers])->assertOk();

        // While still live, second attempt is blocked
        $this->getJson("/api/student/exams/{$liveExam->id}/start")->assertOk()
            ->assertJsonPath('already_submitted', true);

        // Once end_time passes, exam enters practice mode and allows retake
        $liveExam->update(['end_time' => now()->subMinute()]);

        $retakeStart = $this->getJson("/api/student/exams/{$liveExam->id}/start")->assertOk();
        $retakeStart->assertJsonPath('already_submitted', false)
            ->assertJsonPath('security_config.can_retake', true);
        $this->assertGreaterThan(1000, $retakeStart->json('remaining_seconds'));
    }

    public function test_course_builder_practice_exam_allows_retake_and_leaderboard_rules_for_live_vs_practice(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000003']);
        $studentA = User::factory()->create(['name' => 'Live Taker', 'role' => User::ROLE_STUDENT, 'phone' => '01733333333']);
        $studentB = User::factory()->create(['name' => 'Late Practice Taker', 'role' => User::ROLE_STUDENT, 'phone' => '01744444444']);
        $course = Course::create([
            'instructor_id' => $admin->id,
            'title' => 'Physics Batch',
            'slug' => 'physics-batch',
            'price' => 0,
            'is_free' => true,
            'status' => Course::STATUS_PUBLISHED,
        ]);
        foreach ([$studentA, $studentB] as $stu) {
            Enrollment::create([
                'user_id' => $stu->id,
                'course_id' => $course->id,
                'status' => Enrollment::STATUS_ACTIVE,
            ]);
        }

        // 1) Practice exam created via Course Builder allows retake and NEVER enters leaderboard
        Sanctum::actingAs($admin);
        $cbRes = $this->postJson("/api/builder/{$course->id}/exams/create", [
            'title' => 'Course Practice Quiz',
            'exam_type' => 'practice',
            'duration_minutes' => 10,
            'status' => 'published',
        ])->assertCreated();
        $practiceExam = Exam::findOrFail($cbRes->json('exam.id'));
        $this->assertFalse((bool) $practiceExam->one_attempt_only);

        $pq = ExamQuestion::create([
            'exam_id' => $practiceExam->id,
            'question_text' => 'PQ1',
            'question_type' => ExamQuestion::TYPE_SINGLE_CHOICE,
            'marks' => 5,
            'order' => 1,
            'options' => [
                ['id' => '1', 'text' => 'Correct'],
                ['id' => '2', 'text' => 'Wrong'],
            ],
            'correct_answers' => ['1'],
        ]);
        $practiceExam->recalculateTotalMarks();

        Sanctum::actingAs($studentA);
        for ($i = 0; $i < 2; $i++) {
            $s = $this->getJson("/api/student/exams/{$practiceExam->id}/start")->assertOk();
            $s->assertJsonPath('already_submitted', false);
            $subRes = $this->postJson("/api/student/exams/{$practiceExam->id}/submit", [
                'submission_id' => $s->json('submission.id'),
                'answers' => [['question_id' => $pq->id, 'student_answer' => ['1']]],
            ])->assertOk();
            $subRes->assertJsonPath('summary.attempt_type', ExamSubmission::ATTEMPT_PRACTICE)
                ->assertJsonPath('summary.counts_for_leaderboard', false);
        }

        $lbAfterPractice = $this->getJson("/api/student/leaderboard?course_id={$course->id}&period=all")->assertOk();
        $this->assertSame(0, (int) $lbAfterPractice->json('total_participants'));
        $this->assertEquals(0.0, (float) $lbAfterPractice->json('current_user.total_points'));

        // 2) Live exam taken while LIVE enters leaderboard; after it expires into practice mode,
        //    new attempts or retakes do NOT enter leaderboard, while earlier live takers stay!
        Sanctum::actingAs($admin);
        $liveCbRes = $this->postJson("/api/builder/{$course->id}/exams/create", [
            'title' => 'Course Live Exam',
            'exam_type' => 'live',
            'duration_minutes' => 30,
            'start_time' => now()->subMinutes(10)->toIso8601String(),
            'end_time' => now()->addMinutes(20)->toIso8601String(),
            'status' => 'published',
        ])->assertCreated();
        $liveExam = Exam::findOrFail($liveCbRes->json('exam.id'));

        $lq1 = ExamQuestion::create([
            'exam_id' => $liveExam->id,
            'question_text' => 'LQ1',
            'question_type' => ExamQuestion::TYPE_SINGLE_CHOICE,
            'marks' => 5,
            'order' => 1,
            'options' => [['id' => '1', 'text' => 'A'], ['id' => '2', 'text' => 'B']],
            'correct_answers' => ['1'],
        ]);
        $lq2 = ExamQuestion::create([
            'exam_id' => $liveExam->id,
            'question_text' => 'LQ2',
            'question_type' => ExamQuestion::TYPE_SINGLE_CHOICE,
            'marks' => 5,
            'order' => 2,
            'options' => [['id' => '1', 'text' => 'A'], ['id' => '2', 'text' => 'B']],
            'correct_answers' => ['1'],
        ]);
        $liveExam->recalculateTotalMarks();

        // Student A takes the live exam while it is live and scores 5/10
        Sanctum::actingAs($studentA);
        $liveStartA = $this->getJson("/api/student/exams/{$liveExam->id}/start")->assertOk();
        $liveSubmitA = $this->postJson("/api/student/exams/{$liveExam->id}/submit", [
            'submission_id' => $liveStartA->json('submission.id'),
            'answers' => [
                ['question_id' => $lq1->id, 'student_answer' => ['1']],
                ['question_id' => $lq2->id, 'student_answer' => ['2']],
            ],
        ])->assertOk();
        $liveSubmitA->assertJsonPath('summary.attempt_type', ExamSubmission::ATTEMPT_LIVE)
            ->assertJsonPath('summary.counts_for_leaderboard', true)
            ->assertJsonPath('summary.merit_position', 1);

        // Live exam expires and transitions to practice mode
        $liveExam->update(['end_time' => now()->subMinute()]);

        // Student A retakes it in practice mode and scores 10/10
        $practiceRetakeA = $this->getJson("/api/student/exams/{$liveExam->id}/start")->assertOk();
        $practiceRetakeA->assertJsonPath('already_submitted', false);
        $retakeSubmitA = $this->postJson("/api/student/exams/{$liveExam->id}/submit", [
            'submission_id' => $practiceRetakeA->json('submission.id'),
            'answers' => [
                ['question_id' => $lq1->id, 'student_answer' => ['1']],
                ['question_id' => $lq2->id, 'student_answer' => ['1']],
            ],
        ])->assertOk();
        $retakeSubmitA->assertJsonPath('summary.attempt_type', ExamSubmission::ATTEMPT_PRACTICE)
            ->assertJsonPath('summary.counts_for_leaderboard', false)
            ->assertJsonPath('summary.merit_position', null);

        // Student B takes the expired live exam for the first time in practice mode and scores 10/10
        Sanctum::actingAs($studentB);
        $practiceStartB = $this->getJson("/api/student/exams/{$liveExam->id}/start")->assertOk();
        $practiceStartB->assertJsonPath('already_submitted', false);
        $practiceSubmitB = $this->postJson("/api/student/exams/{$liveExam->id}/submit", [
            'submission_id' => $practiceStartB->json('submission.id'),
            'answers' => [
                ['question_id' => $lq1->id, 'student_answer' => ['1']],
                ['question_id' => $lq2->id, 'student_answer' => ['1']],
            ],
        ])->assertOk();
        $practiceSubmitB->assertJsonPath('summary.attempt_type', ExamSubmission::ATTEMPT_PRACTICE)
            ->assertJsonPath('summary.counts_for_leaderboard', false)
            ->assertJsonPath('summary.merit_position', null);

        // Leaderboard still has ONLY Student A with their original live score (5.0), and NEVER Student B!
        Sanctum::actingAs($studentA);
        $lbFinalA = $this->getJson("/api/student/leaderboard?course_id={$course->id}&period=all")->assertOk();
        $this->assertSame(1, (int) $lbFinalA->json('total_participants'));
        $this->assertSame($studentA->id, (int) $lbFinalA->json('leaderboard.0.user_id'));
        $this->assertEquals(5.0, (float) $lbFinalA->json('leaderboard.0.total_points'));
        $this->assertEquals(5.0, (float) $lbFinalA->json('current_user.total_points'));

        Sanctum::actingAs($studentB);
        $lbFinalB = $this->getJson("/api/student/leaderboard?course_id={$course->id}&period=all")->assertOk();
        $this->assertNull($lbFinalB->json('current_user.rank'));
        $this->assertEquals(0.0, (float) $lbFinalB->json('current_user.total_points'));
        $this->assertSame(0, (int) $lbFinalB->json('current_user.exams_count'));
    }
}
