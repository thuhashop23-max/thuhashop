<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseRoutine;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudyMaterialScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function createCourseWithStudent(): array
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => 'active',
        ]);

        $student = User::factory()->create([
            'role' => User::ROLE_STUDENT,
            'status' => 'active',
        ]);

        $outsider = User::factory()->create([
            'role' => User::ROLE_STUDENT,
            'status' => 'active',
        ]);

        $course = Course::create([
            'title' => 'HSC Chemistry Batch',
            'slug' => 'hsc-chemistry-batch',
            'price' => 1500,
            'status' => Course::STATUS_PUBLISHED,
            'instructor_id' => $admin->id,
        ]);

        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'enrolled_at' => now(),
        ]);

        $section = CourseSection::create([
            'course_id' => $course->id,
            'title' => 'Chapter 1',
            'sort_order' => 1,
        ]);

        $lesson = Lesson::create([
            'course_id' => $course->id,
            'section_id' => $section->id,
            'title' => 'Lecture 1',
            'slug' => 'lecture-1',
            'duration_minutes' => 45,
            'is_preview' => false,
            'status' => 'published',
            'sort_order' => 1,
        ]);

        return [$admin, $student, $outsider, $course, $lesson];
    }

    public function test_future_scheduled_routine_study_material_is_locked_and_url_is_hidden_until_start_time(): void
    {
        [$admin, $student, $outsider, $course] = $this->createCourseWithStudent();

        $futureMaterial = CourseRoutine::create([
            'course_id' => $course->id,
            'created_by' => $admin->id,
            'type' => CourseRoutine::TYPE_MATERIAL,
            'title' => 'Organic Chemistry Secret Sheet',
            'start_time' => now()->addHours(3),
            'link_url' => 'https://drive.google.com/file/d/secret-future-sheet/view',
            'action_text' => 'নোট ডাউনলোড',
            'status' => 'upcoming',
        ]);

        $releasedMaterial = CourseRoutine::create([
            'course_id' => $course->id,
            'created_by' => $admin->id,
            'type' => CourseRoutine::TYPE_MATERIAL,
            'title' => 'Chapter 1 Released Sheet',
            'start_time' => now()->subMinutes(15),
            'link_url' => 'https://drive.google.com/file/d/released-sheet/view',
            'action_text' => 'নোট ডাউনলোড',
            'status' => 'published',
        ]);

        // 1. Student fetches routine: future material MUST be locked and MUST NOT expose link_url
        Sanctum::actingAs($student);
        $routineResponse = $this->getJson('/api/student/routine');
        $routineResponse->assertOk();

        $events = collect($routineResponse->json('events'));
        $futureEvt = $events->firstWhere('id', $futureMaterial->id);
        $releasedEvt = $events->firstWhere('id', $releasedMaterial->id);

        $this->assertNotNull($futureEvt);
        $this->assertTrue($futureEvt['is_locked']);
        $this->assertTrue($futureEvt['is_upcoming']);
        $this->assertNull($futureEvt['action_url']);
        $this->assertNull($futureEvt['access_url']);
        $this->assertStringNotContainsString('secret-future-sheet', json_encode($futureEvt));

        $this->assertNotNull($releasedEvt);
        $this->assertFalse($releasedEvt['is_locked']);
        $this->assertFalse($releasedEvt['is_upcoming']);
        $this->assertSame('https://drive.google.com/file/d/released-sheet/view', $releasedEvt['action_url']);
        $this->assertSame("/api/student/routine/{$releasedMaterial->id}/access", $releasedEvt['access_url']);

        // 2. Direct access to future material BEFORE start_time MUST return 403
        $token = $student->createToken('test-device')->plainTextToken;
        $blockedRes = $this->getJson("/api/student/routine/{$futureMaterial->id}/access?token={$token}");
        $blockedRes->assertStatus(403)
            ->assertJsonPath('is_locked', true);

        // 3. Direct access to released material redirects cleanly to target URL
        $allowedRes = $this->get("/api/student/routine/{$releasedMaterial->id}/access?token={$token}");
        $allowedRes->assertRedirect('https://drive.google.com/file/d/released-sheet/view');

        // 4. Unenrolled outsider cannot access even released material
        $outsiderToken = $outsider->createToken('outsider-device')->plainTextToken;
        Sanctum::actingAs($outsider);
        $this->getJson("/api/student/routine/{$releasedMaterial->id}/access?token={$outsiderToken}")
            ->assertStatus(403);
    }

    public function test_future_scheduled_lesson_attachments_block_early_download_for_files_and_external_links(): void
    {
        Storage::fake('local');
        [$admin, $student, , $course, $lesson] = $this->createCourseWithStudent();

        Storage::put('private/attachments/secret-note.pdf', 'PDF-DATA');

        $scheduledFile = LessonAttachment::create([
            'lesson_id' => $lesson->id,
            'file_name' => 'Secret Note.pdf',
            'file_type' => 'pdf',
            'file_size' => 1024,
            'file_path' => 'private/attachments/secret-note.pdf',
            'is_private' => true,
            'available_at' => now()->addHours(2),
        ]);

        $scheduledLink = LessonAttachment::create([
            'lesson_id' => $lesson->id,
            'file_name' => 'Secret Drive Sheet',
            'file_type' => 'google_drive',
            'file_size' => 0,
            'file_path' => 'https://drive.google.com/file/d/secret-drive-link/view',
            'is_private' => false,
            'available_at' => now()->addHours(2),
        ]);

        $studentToken = $student->createToken('student-device')->plainTextToken;
        Sanctum::actingAs($student);

        // Lesson API MUST mark attachments locked and redact external link URLs
        $lessonRes = $this->getJson("/api/learning/{$course->id}/lessons/{$lesson->id}");
        $lessonRes->assertOk();
        $attachments = collect($lessonRes->json('lesson.attachments'));

        $filePayload = $attachments->firstWhere('id', $scheduledFile->id);
        $linkPayload = $attachments->firstWhere('id', $scheduledLink->id);

        $this->assertTrue($filePayload['is_locked']);
        $this->assertNull($filePayload['file_path']);
        $this->assertTrue($linkPayload['is_locked']);
        $this->assertNull($linkPayload['file_path']);
        $this->assertStringNotContainsString('secret-drive-link', json_encode($linkPayload));

        // Direct download of BOTH local file and external link MUST return 403 before available_at
        $this->getJson("/api/learning/attachments/{$scheduledFile->id}/download?token={$studentToken}")
            ->assertStatus(403)
            ->assertJsonPath('is_locked', true);

        $this->getJson("/api/learning/attachments/{$scheduledLink->id}/download?token={$studentToken}")
            ->assertStatus(403)
            ->assertJsonPath('is_locked', true);

        // Admin can still download/preview before available_at
        $adminToken = $admin->createToken('admin-device')->plainTextToken;
        Sanctum::actingAs($admin);
        $this->get("/api/learning/attachments/{$scheduledLink->id}/download?token={$adminToken}")
            ->assertRedirect('https://drive.google.com/file/d/secret-drive-link/view');

        // Admin unlocks attachment via schedule endpoint
        $this->patchJson("/api/builder/attachments/{$scheduledLink->id}/schedule", [
            'available_at' => null,
        ])->assertOk();

        // Now student can access the unlocked external link
        Sanctum::actingAs($student);
        $this->get("/api/learning/attachments/{$scheduledLink->id}/download?token={$studentToken}")
            ->assertRedirect('https://drive.google.com/file/d/secret-drive-link/view');
    }

    public function test_lesson_attachment_linked_in_future_routine_material_is_also_blocked_until_routine_time(): void
    {
        Storage::fake('local');
        [$admin, $student, , $course, $lesson] = $this->createCourseWithStudent();

        Storage::put('private/attachments/routine-linked.pdf', 'PDF-DATA');

        $attachment = LessonAttachment::create([
            'lesson_id' => $lesson->id,
            'file_name' => 'Routine Linked Sheet.pdf',
            'file_type' => 'pdf',
            'file_size' => 512,
            'file_path' => 'private/attachments/routine-linked.pdf',
            'is_private' => true,
            'available_at' => null,
        ]);

        CourseRoutine::create([
            'course_id' => $course->id,
            'created_by' => $admin->id,
            'type' => CourseRoutine::TYPE_MATERIAL,
            'title' => 'Scheduled PDF Release',
            'start_time' => now()->addHours(4),
            'link_url' => "/api/learning/attachments/{$attachment->id}/download",
            'status' => 'upcoming',
        ]);

        $studentToken = $student->createToken('student-device')->plainTextToken;
        Sanctum::actingAs($student);

        // Even though attachment.available_at is null, the future routine schedule blocks early download!
        $this->getJson("/api/learning/attachments/{$attachment->id}/download?token={$studentToken}")
            ->assertStatus(403)
            ->assertJsonPath('is_locked', true);
    }
}
