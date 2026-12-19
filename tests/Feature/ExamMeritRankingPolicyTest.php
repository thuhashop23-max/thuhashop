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

class ExamMeritRankingPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_four_step_merit_ranking_policy_orders_candidates_correctly(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000001']);

        $course = Course::create([
            'instructor_id' => $admin->id,
            'title' => 'Merit Policy Course',
            'slug' => 'merit-policy-course',
            'price' => 0,
            'is_free' => true,
            'status' => Course::STATUS_PUBLISHED,
        ]);

        $exam = Exam::create([
            'created_by' => $admin->id,
            'course_id' => $course->id,
            'title' => 'Admission Merit Policy Test Exam',
            'slug' => 'admission-merit-policy-test',
            'total_marks' => 10,
            'has_negative_marking' => true,
            'negative_marks' => 0.25,
            'duration_minutes' => 30,
            'status' => Exam::STATUS_PUBLISHED,
        ]);

        // Create 10 questions: Q1..Q4 are marked as Advanced (hard), Q5..Q10 are normal
        $questions = [];
        for ($i = 1; $i <= 10; $i++) {
            $questions[$i] = ExamQuestion::create([
                'exam_id' => $exam->id,
                'question_text' => "Question {$i}",
                'question_type' => ExamQuestion::TYPE_SINGLE_CHOICE,
                'marks' => 1,
                'negative_marks' => 0.25,
                'is_advanced' => $i <= 4,
                'order' => $i,
                'options' => [
                    ['id' => '1', 'text' => 'Option A'],
                    ['id' => '2', 'text' => 'Option B'],
                ],
                'correct_answers' => ['1'],
            ]);
        }
        $exam->recalculateTotalMarks();

        $s1 = User::factory()->create(['name' => 'Rank1 Higher Net Score', 'role' => User::ROLE_STUDENT, 'phone' => '01710000001']);
        $s2 = User::factory()->create(['name' => 'Rank2 TieNet MoreCorrect', 'role' => User::ROLE_STUDENT, 'phone' => '01710000002']);
        $s3 = User::factory()->create(['name' => 'Rank3 TieCorrect MoreAdv', 'role' => User::ROLE_STUDENT, 'phone' => '01710000003']);
        $s4 = User::factory()->create(['name' => 'Rank4 TieAdv FasterTime', 'role' => User::ROLE_STUDENT, 'phone' => '01710000004']);
        $s5 = User::factory()->create(['name' => 'Rank5 TieAdv SlowerTime', 'role' => User::ROLE_STUDENT, 'phone' => '01710000005']);

        foreach ([$s1, $s2, $s3, $s4, $s5] as $stu) {
            Enrollment::create([
                'user_id' => $stu->id,
                'course_id' => $course->id,
                'status' => Enrollment::STATUS_ACTIVE,
            ]);
        }

        // Helper to submit an exam with controlled started_at duration
        $submitFor = function (User $student, array $answerMap, int $elapsedSeconds) use ($exam, $questions): ExamSubmission {
            Sanctum::actingAs($student);

            ExamSubmission::create([
                'exam_id' => $exam->id,
                'user_id' => $student->id,
                'started_at' => now()->subSeconds($elapsedSeconds),
                'total_marks' => $exam->total_marks,
                'total_questions' => count($questions),
                'status' => ExamSubmission::STATUS_IN_PROGRESS,
            ]);

            $payload = [];
            foreach ($answerMap as $qIndex => $optId) {
                $payload[] = [
                    'question_id' => $questions[$qIndex]->id,
                    'student_answer' => [$optId],
                ];
            }

            $res = $this->postJson("/api/student/exams/{$exam->id}/submit", [
                'answers' => $payload,
            ]);
            $res->assertOk();

            return ExamSubmission::where('exam_id', $exam->id)
                ->where('user_id', $student->id)
                ->firstOrFail();
        };

        // 1) Student 1: 7 correct (Q5..Q10 + Q1), 0 wrong => Net = 7.00 (Wins on Step 01: Highest Net Score)
        $sub1 = $submitFor($s1, [1 => '1', 5 => '1', 6 => '1', 7 => '1', 8 => '1', 9 => '1', 10 => '1'], 900);

        // 2) Student 2: 6 correct (Q5..Q10), 4 wrong (Q1..Q4 => -1.00) => Net = 5.00, Correct = 6, Adv = 0
        //    Wins against S3/S4/S5 on Step 02 (6 correct > 5 correct, despite identical Net Score = 5.00!)
        $sub2 = $submitFor($s2, [1 => '2', 2 => '2', 3 => '2', 4 => '2', 5 => '1', 6 => '1', 7 => '1', 8 => '1', 9 => '1', 10 => '1'], 800);

        // 3) Student 3: 5 correct (Q1, Q2, Q3, Q4 [4 adv], Q5), 0 wrong => Net = 5.00, Correct = 5, Adv = 4, Time = 700s
        //    Wins against S4/S5 on Step 03 (4 advanced correct > 2 advanced correct!)
        $sub3 = $submitFor($s3, [1 => '1', 2 => '1', 3 => '1', 4 => '1', 5 => '1'], 700);

        // 4) Student 4: 5 correct (Q1, Q2 [2 adv], Q5, Q6, Q7), 0 wrong => Net = 5.00, Correct = 5, Adv = 2, Time = 200s
        //    Wins against S5 on Step 04 (200s < 500s!)
        $sub4 = $submitFor($s4, [1 => '1', 2 => '1', 5 => '1', 6 => '1', 7 => '1'], 200);

        // 5) Student 5: 5 correct (Q1, Q2 [2 adv], Q5, Q6, Q7), 0 wrong => Net = 5.00, Correct = 5, Adv = 2, Time = 500s
        $sub5 = $submitFor($s5, [1 => '1', 2 => '1', 5 => '1', 6 => '1', 7 => '1'], 500);

        $this->assertEquals(7.0, (float) $sub1->obtained_marks);
        $this->assertEquals(5.0, (float) $sub2->obtained_marks);
        $this->assertEquals(6, $sub2->total_correct);
        $this->assertEquals(0, $sub2->advanced_correct_count);
        $this->assertEquals(5.0, (float) $sub3->obtained_marks);
        $this->assertEquals(4, $sub3->advanced_correct_count);
        $this->assertEquals(2, $sub4->advanced_correct_count);
        $this->assertEquals(2, $sub5->advanced_correct_count);

        // Verify individual getMeritPosition() for all 5 students
        $this->assertSame(1, $sub1->getMeritPosition(), 'Step 01: Highest Net Score must be Rank #1');
        $this->assertSame(2, $sub2->getMeritPosition(), 'Step 02: Highest Correct Answers must be Rank #2');
        $this->assertSame(3, $sub3->getMeritPosition(), 'Step 03: Highest Advanced Correct must be Rank #3');
        $this->assertSame(4, $sub4->getMeritPosition(), 'Step 04: Shortest Completion Time must be Rank #4');
        $this->assertSame(5, $sub5->getMeritPosition(), 'Step 04: Longer Completion Time must be Rank #5');

        // Verify Admin Submissions Merit List API returns exact order
        Sanctum::actingAs($admin);
        $listRes = $this->getJson("/api/exams/{$exam->id}/submissions");
        $listRes->assertOk()
            ->assertJsonPath('stats.advanced_questions_count', 4)
            ->assertJsonPath('submissions.data.0.user_id', $s1->id)
            ->assertJsonPath('submissions.data.0.merit_position', 1)
            ->assertJsonPath('submissions.data.1.user_id', $s2->id)
            ->assertJsonPath('submissions.data.1.merit_position', 2)
            ->assertJsonPath('submissions.data.2.user_id', $s3->id)
            ->assertJsonPath('submissions.data.2.merit_position', 3)
            ->assertJsonPath('submissions.data.3.user_id', $s4->id)
            ->assertJsonPath('submissions.data.3.merit_position', 4)
            ->assertJsonPath('submissions.data.4.user_id', $s5->id)
            ->assertJsonPath('submissions.data.4.merit_position', 5);

        // Verify searching for S5 preserves true global merit_position (#5, NOT #1!)
        $searchRes = $this->getJson("/api/exams/{$exam->id}/submissions?search=" . urlencode($s5->name));
        $searchRes->assertOk()
            ->assertJsonPath('submissions.data.0.user_id', $s5->id)
            ->assertJsonPath('submissions.data.0.merit_position', 5);

        // Verify toggling is_advanced dynamically recalculates advanced_correct_count!
        // Mark Q6 and Q7 as advanced and unmark Q3 and Q4 => now S4 & S5 have 4 adv, S3 has 2 adv!
        $this->patchJson("/api/exams/{$exam->id}/questions/{$questions[3]->id}/toggle-advanced", ['is_advanced' => false])->assertOk();
        $this->patchJson("/api/exams/{$exam->id}/questions/{$questions[4]->id}/toggle-advanced", ['is_advanced' => false])->assertOk();
        $this->patchJson("/api/exams/{$exam->id}/questions/{$questions[6]->id}/toggle-advanced", ['is_advanced' => true])->assertOk();
        $this->patchJson("/api/exams/{$exam->id}/questions/{$questions[7]->id}/toggle-advanced", ['is_advanced' => true])->assertOk();

        $this->assertSame(3, $sub4->fresh()->getMeritPosition(), 'After toggling advanced questions, S4 (4 adv, faster) must move up to Rank #3');
        $this->assertSame(4, $sub5->fresh()->getMeritPosition(), 'After toggling advanced questions, S5 (4 adv, slower) must be Rank #4');
        $this->assertSame(5, $sub3->fresh()->getMeritPosition(), 'After toggling advanced questions, S3 (2 adv) must drop to Rank #5');
    }
}
