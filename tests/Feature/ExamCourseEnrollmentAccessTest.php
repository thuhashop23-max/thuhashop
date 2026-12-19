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

class ExamCourseEnrollmentAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function createPublishedExam(User $admin, ?Course $course = null, bool $usePivotOnly = false): array
    {
        $exam = Exam::create([
            'created_by' => $admin->id,
            'course_id' => ($course && ! $usePivotOnly) ? $course->id : null,
            'title' => 'Scoped Exam ' . rand(100, 9999),
            'slug' => 'scoped-exam-' . rand(1000, 99999),
            'exam_type' => Exam::TYPE_PRACTICE,
            'duration_minutes' => 20,
            'status' => Exam::STATUS_PUBLISHED,
        ]);

        if ($course && $usePivotOnly) {
            $exam->courses()->sync([$course->id]);
        }

        $q = ExamQuestion::create([
            'exam_id' => $exam->id,
            'question_text' => 'Sample Question',
            'question_type' => ExamQuestion::TYPE_SINGLE_CHOICE,
            'marks' => 1,
            'order' => 1,
            'options' => [
                ['id' => '1', 'text' => 'A'],
                ['id' => '2', 'text' => 'B'],
            ],
            'correct_answers' => ['1'],
        ]);
        $exam->recalculateTotalMarks();

        return [$exam->fresh(), $q];
    }

    public function test_students_can_only_view_and_take_exams_from_actively_enrolled_courses(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000010']);
        $studentNoCourse = User::factory()->create(['role' => User::ROLE_STUDENT, 'phone' => '01711110001']);
        $studentCourseA = User::factory()->create(['role' => User::ROLE_STUDENT, 'phone' => '01711110002']);
        $studentExpired = User::factory()->create(['role' => User::ROLE_STUDENT, 'phone' => '01711110003']);

        $courseA = Course::create([
            'instructor_id' => $admin->id,
            'title' => 'Medical Course A',
            'slug' => 'medical-course-a',
            'price' => 1500,
            'is_free' => false,
            'status' => Course::STATUS_PUBLISHED,
        ]);
        $courseB = Course::create([
            'instructor_id' => $admin->id,
            'title' => 'Engineering Course B',
            'slug' => 'engineering-course-b',
            'price' => 2000,
            'is_free' => false,
            'status' => Course::STATUS_PUBLISHED,
        ]);

        Enrollment::create([
            'user_id' => $studentCourseA->id,
            'course_id' => $courseA->id,
            'status' => Enrollment::STATUS_ACTIVE,
        ]);
        Enrollment::create([
            'user_id' => $studentExpired->id,
            'course_id' => $courseA->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'expires_at' => now()->subDay(),
        ]);

        [$examA, $qA] = $this->createPublishedExam($admin, $courseA, false);
        [$examAPivot] = $this->createPublishedExam($admin, $courseA, true);
        [$examB, $qB] = $this->createPublishedExam($admin, $courseB, false);
        [$examUnlinked, $qU] = $this->createPublishedExam($admin, null, false);

        // 1. Un-enrolled student sees 0 exams and is blocked from starting/submitting any exam (even unlinked!)
        Sanctum::actingAs($studentNoCourse);
        $this->getJson('/api/student/exams/available')
            ->assertOk()
            ->assertJsonCount(0, 'exams');

        foreach ([$examA, $examB, $examUnlinked] as $blockedExam) {
            $this->getJson("/api/student/exams/{$blockedExam->id}/start")
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'COURSE_ENROLLMENT_REQUIRED');

            $this->postJson("/api/student/exams/{$blockedExam->id}/heartbeat")
                ->assertStatus(403);

            $this->postJson("/api/student/exams/{$blockedExam->id}/activity", ['event_type' => 'tab_switch'])
                ->assertStatus(403);
        }

        $this->postJson("/api/student/exams/{$examB->id}/submit", [
            'answers' => [['question_id' => $qB->id, 'student_answer' => ['1']]],
        ])->assertStatus(403);

        $this->postJson("/api/student/exams/{$examUnlinked->id}/submit", [
            'answers' => [['question_id' => $qU->id, 'student_answer' => ['1']]],
        ])->assertStatus(403);

        // 2. Expired enrollment student is also blocked
        Sanctum::actingAs($studentExpired);
        $this->getJson('/api/student/exams/available')
            ->assertOk()
            ->assertJsonCount(0, 'exams');
        $this->getJson("/api/student/exams/{$examA->id}/start")->assertStatus(403);

        // 3. Active student enrolled in Course A sees ONLY Course A exams (primary + pivot), and can start & submit them
        Sanctum::actingAs($studentCourseA);
        $availA = $this->getJson('/api/student/exams/available')->assertOk();
        $idsA = collect($availA->json('exams'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$examA->id, $examAPivot->id], $idsA);

        $startRes = $this->getJson("/api/student/exams/{$examA->id}/start")->assertOk();
        $subId = $startRes->json('submission.id');

        $this->postJson("/api/student/exams/{$examA->id}/submit", [
            'submission_id' => $subId,
            'answers' => [['question_id' => $qA->id, 'student_answer' => ['1']]],
        ])->assertOk();

        // Still blocked from Course B exam and unlinked exam!
        $this->getJson("/api/student/exams/{$examB->id}/start")->assertStatus(403);
        $this->getJson("/api/student/exams/{$examUnlinked->id}/start")->assertStatus(403);

        // Cannot bypass via submission review if unenrolled
        $bogusSub = ExamSubmission::create([
            'exam_id' => $examB->id,
            'user_id' => $studentCourseA->id,
            'started_at' => now()->subMinute(),
            'submitted_at' => now(),
            'status' => ExamSubmission::STATUS_EVALUATED,
            'total_marks' => 1,
            'obtained_marks' => 1,
        ]);
        $this->getJson("/api/student/exams/submissions/{$bogusSub->id}")->assertStatus(403);
    }
}
