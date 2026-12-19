<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamActivityLog;
use App\Models\ExamQuestion;
use App\Models\ExamSubmission;
use App\Models\OtpVerification;
use App\Models\User;
use App\Services\ExamProctoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExamAntiCheatingTest extends TestCase
{
    use RefreshDatabase;

    protected function createPrizeExam(User $admin, array $overrides = []): array
    {
        $course = Course::create([
            'instructor_id' => $admin->id,
            'title' => 'Prize Course',
            'slug' => 'prize-course-' . rand(100, 9999),
            'price' => 0,
            'is_free' => true,
            'status' => Course::STATUS_PUBLISHED,
        ]);

        $exam = Exam::create(array_merge([
            'created_by' => $admin->id,
            'course_id' => $course->id,
            'title' => 'National Prize Exam 2026',
            'slug' => 'national-prize-exam-2026-' . rand(100, 999),
            'exam_type' => Exam::TYPE_PRACTICE,
            'total_marks' => 10,
            'duration_minutes' => 20,
            'status' => Exam::STATUS_PUBLISHED,
            'one_attempt_only' => true,
            'require_phone_verification' => true,
            'randomize_questions' => true,
            'randomize_options' => true,
            'enforce_single_device' => true,
            'detect_tab_switching' => true,
            'max_tab_switches' => 3,
            'require_admin_verification' => true,
        ], $overrides));

        $questions = [];
        for ($i = 1; $i <= 10; $i++) {
            $questions[] = ExamQuestion::create([
                'exam_id' => $exam->id,
                'question_text' => "Prize Question #{$i}",
                'question_type' => ExamQuestion::TYPE_SINGLE_CHOICE,
                'marks' => 1,
                'order' => $i,
                'options' => [
                    ['id' => '1', 'text' => "Q{$i} Opt A"],
                    ['id' => '2', 'text' => "Q{$i} Opt B"],
                    ['id' => '3', 'text' => "Q{$i} Opt C"],
                    ['id' => '4', 'text' => "Q{$i} Opt D"],
                ],
                'correct_answers' => ['1'],
            ]);
        }
        $exam->recalculateTotalMarks();
        $exam->courses()->sync([$course->id]);

        return [$exam, $questions, $course];
    }

    protected function enrollStudent(User $student, Course $course): void
    {
        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
        ]);
    }

    public function test_mobile_verification_gate_and_authenticated_otp_flow(): void
    {
        Http::fake();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '+8801700000001']);
        $student = User::factory()->create([
            'role' => User::ROLE_STUDENT,
            'phone' => '+8801711111111',
            'phone_verified_at' => null,
        ]);

        [$exam, , $course] = $this->createPrizeExam($admin);
        $this->enrollStudent($student, $course);

        Sanctum::actingAs($student);

        // Unverified student is blocked with PHONE_VERIFICATION_REQUIRED
        $blocked = $this->getJson("/api/student/exams/{$exam->id}/start");
        $blocked->assertStatus(403)
            ->assertJsonPath('error_code', 'PHONE_VERIFICATION_REQUIRED');

        // Send OTP and verify it
        $this->postJson('/api/student/phone-verification/send-otp')->assertOk();

        // Replace OTP hash with known code for deterministic verification
        $otpRow = OtpVerification::where('phone', '+8801711111111')->latest()->firstOrFail();
        $otpRow->update(['otp_hash' => Hash::make('654321')]);

        $this->postJson('/api/student/phone-verification/verify-otp', ['otp' => '654321'])
            ->assertOk()
            ->assertJsonPath('phone_verified', true);

        $this->assertNotNull($student->fresh()->phone_verified_at);

        // Now student can start the exam cleanly!
        $startRes = $this->getJson("/api/student/exams/{$exam->id}/start");
        $startRes->assertOk()
            ->assertJsonPath('already_submitted', false)
            ->assertJsonStructure(['server_time', 'expires_at', 'remaining_seconds', 'security_config', 'questions']);
    }

    public function test_question_and_option_randomization_persists_across_reloads_and_one_attempt_enforced(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '+8801700000001']);
        $student = User::factory()->create([
            'role' => User::ROLE_STUDENT,
            'phone' => '+8801722222222',
            'phone_verified_at' => now(),
        ]);

        [$exam, $questions, $course] = $this->createPrizeExam($admin);
        $this->enrollStudent($student, $course);
        Sanctum::actingAs($student);

        $firstLoad = $this->getJson("/api/student/exams/{$exam->id}/start")->assertOk();
        $firstQOrder = array_column($firstLoad->json('questions'), 'id');
        $firstOptOrder = array_column($firstLoad->json('questions.0.options'), 'id');

        // Reloading the exam MUST return the exact same per-student randomized order
        $secondLoad = $this->getJson("/api/student/exams/{$exam->id}/start")->assertOk();
        $this->assertSame($firstQOrder, array_column($secondLoad->json('questions'), 'id'));
        $this->assertSame($firstOptOrder, array_column($secondLoad->json('questions.0.options'), 'id'));

        // Verify persisted question_order & option_orders exist on submission
        $sub = ExamSubmission::where('exam_id', $exam->id)->where('user_id', $student->id)->firstOrFail();
        $this->assertCount(10, $sub->question_order);
        $this->assertCount(10, $sub->option_orders);

        // Submit once (all correct = 10/10)
        $answers = array_map(fn ($q) => ['question_id' => $q->id, 'student_answer' => ['1']], $questions);
        $submit1 = $this->postJson("/api/student/exams/{$exam->id}/submit", ['answers' => $answers]);
        $submit1->assertOk()
            ->assertJsonPath('summary.obtained_marks', 10)
            ->assertJsonPath('summary.verification_status', 'pending'); // require_admin_verification is true!

        // Attempting a second time MUST be blocked (One Account, One Attempt)
        $reStart = $this->getJson("/api/student/exams/{$exam->id}/start")->assertOk();
        $reStart->assertJsonPath('already_submitted', true);

        // Attempting to re-submit with different answers MUST NOT overwrite original score
        $wrongAnswers = array_map(fn ($q) => ['question_id' => $q->id, 'student_answer' => ['2']], $questions);
        $submit2 = $this->postJson("/api/student/exams/{$exam->id}/submit", ['answers' => $wrongAnswers])->assertOk();
        $submit2->assertJsonPath('already_submitted', true)
            ->assertJsonPath('summary.obtained_marks', 10);
    }

    public function test_server_side_timer_heartbeat_and_auto_submission_on_expiry(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '+8801700000001']);
        $student = User::factory()->create([
            'role' => User::ROLE_STUDENT,
            'phone' => '+8801733333333',
            'phone_verified_at' => now(),
        ]);

        [$exam, $questions, $course] = $this->createPrizeExam($admin);
        $this->enrollStudent($student, $course);
        Sanctum::actingAs($student);

        $this->getJson("/api/student/exams/{$exam->id}/start")->assertOk();

        // Save 4 correct draft answers via heartbeat
        $drafts = [];
        for ($i = 0; $i < 4; $i++) {
            $drafts[$questions[$i]->id] = ['student_answer' => ['1'], 'attachments' => []];
        }

        $hb1 = $this->postJson("/api/student/exams/{$exam->id}/heartbeat", ['draft_answers' => $drafts]);
        $hb1->assertOk()->assertJsonPath('expired', false);
        $this->assertGreaterThan(1000, $hb1->json('remaining_seconds'));

        // Simulate server deadline expiration
        $sub = ExamSubmission::where('exam_id', $exam->id)->where('user_id', $student->id)->firstOrFail();
        $sub->update(['expires_at' => now()->subSeconds(5)]);

        // Server-side auto submission grades saved draft_answers automatically!
        $autoCount = app(ExamProctoringService::class)->autoSubmitExpiredSubmissions($exam->id);
        $this->assertSame(1, $autoCount);

        $sub->refresh();
        $this->assertSame(ExamSubmission::STATUS_EVALUATED, $sub->status);
        $this->assertTrue($sub->auto_submitted);
        $this->assertSame('time_expired', $sub->auto_submit_reason);
        $this->assertEquals(4.0, (float) $sub->obtained_marks);
    }

    public function test_tab_switching_detection_suspicious_log_single_device_lock_and_admin_verification(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '+8801700000001']);
        $studentA = User::factory()->create([
            'role' => User::ROLE_STUDENT,
            'phone' => '+8801744444444',
            'password' => 'password123',
            'phone_verified_at' => now(),
        ]);
        $studentB = User::factory()->create([
            'role' => User::ROLE_STUDENT,
            'phone' => '+8801755555555',
            'phone_verified_at' => now(),
        ]);

        [$exam, $questions, $course] = $this->createPrizeExam($admin, ['max_tab_switches' => 3]);
        $this->enrollStudent($studentA, $course);
        $this->enrollStudent($studentB, $course);

        // Student A logs in on Device 1 and starts exam
        $login1 = $this->postJson('/api/auth/login', ['phone' => '01744444444', 'password' => 'password123'])->assertOk();
        $token1 = $login1->json('token');

        $this->withHeader('Authorization', "Bearer {$token1}")
            ->getJson("/api/student/exams/{$exam->id}/start")
            ->assertOk();

        // Tab Switch 1, 2, 3 => 3rd triggers should_auto_submit = true and flags suspicious!
        $a1 = $this->withHeader('Authorization', "Bearer {$token1}")
            ->postJson("/api/student/exams/{$exam->id}/activity", ['event_type' => 'tab_switch'])
            ->assertOk();
        $a1->assertJsonPath('tab_switch_count', 1)->assertJsonPath('should_auto_submit', false);

        $a2 = $this->withHeader('Authorization', "Bearer {$token1}")
            ->postJson("/api/student/exams/{$exam->id}/activity", ['event_type' => 'tab_switch'])
            ->assertOk();
        $a2->assertJsonPath('tab_switch_count', 2)->assertJsonPath('is_flagged_suspicious', true);

        // Meanwhile Student A logs in from Device 2 during active exam => revokes Device 1 token & logs critical multiple_device_detected!
        $login2 = $this->postJson('/api/auth/login', ['phone' => '01744444444', 'password' => 'password123'])->assertOk();
        $token2 = $login2->json('token');

        $this->assertDatabaseHas('exam_activity_logs', [
            'exam_id' => $exam->id,
            'user_id' => $studentA->id,
            'event_type' => 'multiple_device_detected',
            'severity' => ExamActivityLog::SEVERITY_CRITICAL,
        ]);

        // Only 1 active token should remain for Student A (Device 1 was revoked!)
        $this->assertSame(1, $studentA->tokens()->count());

        // 3rd tab switch using new token reaches max_tab_switches (3)
        $a3 = $this->withHeader('Authorization', "Bearer {$token2}")
            ->postJson("/api/student/exams/{$exam->id}/activity", ['event_type' => 'tab_switch'])
            ->assertOk();
        $a3->assertJsonPath('tab_switch_count', 3)->assertJsonPath('should_auto_submit', true);

        // Auto-submit Student A with 10/10 marks
        $answersAllCorrect = array_map(fn ($q) => ['question_id' => $q->id, 'student_answer' => ['1']], $questions);
        $this->withHeader('Authorization', "Bearer {$token2}")
            ->postJson("/api/student/exams/{$exam->id}/submit", [
                'answers' => $answersAllCorrect,
                'auto_submitted' => true,
                'auto_submit_reason' => 'tab_switch_limit',
            ])
            ->assertOk();

        // Student B takes exam cleanly and gets 8/10 marks
        Sanctum::actingAs($studentB);
        $this->getJson("/api/student/exams/{$exam->id}/start")->assertOk();
        $answers8 = array_map(fn ($q, $i) => ['question_id' => $q->id, 'student_answer' => [$i < 8 ? '1' : '2']], $questions, array_keys($questions));
        $this->postJson("/api/student/exams/{$exam->id}/submit", ['answers' => $answers8])->assertOk();

        $subA = ExamSubmission::where('exam_id', $exam->id)->where('user_id', $studentA->id)->firstOrFail();
        $subB = ExamSubmission::where('exam_id', $exam->id)->where('user_id', $studentB->id)->firstOrFail();

        // Admin inspects Student A's submission details + suspicious activity logs, then Disqualifies Student A and Verifies Student B!
        Sanctum::actingAs($admin);

        $detailsA = $this->getJson("/api/exams/{$exam->id}/submissions/{$subA->id}")->assertOk();
        $this->assertGreaterThanOrEqual(4, count($detailsA->json('submission.activity_logs')));

        // Disqualify Student A for cheating
        $this->postJson("/api/exams/{$exam->id}/submissions/{$subA->id}/verify", [
            'verification_status' => 'disqualified',
            'verification_notes' => 'Multiple devices and excessive tab switching detected',
        ])->assertOk()
            ->assertJsonPath('submission.verification_status', 'disqualified');

        // Bulk verify clean submissions -> verifies Student B (clean), skips Student A (disqualified/flagged)
        $this->postJson("/api/exams/{$exam->id}/submissions/bulk-verify")
            ->assertOk()
            ->assertJsonPath('verified_count', 1);

        $this->assertSame('verified', $subB->fresh()->verification_status);
        $this->assertSame(0, $subA->fresh()->getMeritPosition(), 'Disqualified candidate must be excluded from Merit Position');
        $this->assertSame(1, $subB->fresh()->getMeritPosition(), 'Clean verified Student B must become Rank #1 after Student A is disqualified');
    }
}
