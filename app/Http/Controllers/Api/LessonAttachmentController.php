<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LessonAttachmentController extends Controller
{
    protected function canManageCourse($user, $course): bool
    {
        return $user->isAdmin()
            || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard())
            || $course->isAssignedTeacher($user->id);
    }

    protected function canManageLesson($user, Lesson $lesson): bool
    {
        if ($user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard())) {
            return true;
        }

        $courseIds = $lesson->allCourseIds();
        if (empty($courseIds)) {
            return false;
        }

        return Course::whereIn('id', $courseIds)
            ->get()
            ->contains(fn (Course $c) => $c->isAssignedTeacher($user->id));
    }

    /**
     * Upload a physical file attachment for a lesson.
     */
    public function upload(Request $request, Lesson $lesson): JsonResponse
    {
        $user = auth()->user();
        if (! $this->canManageLesson($user, $lesson)) {
            abort(403, 'এই লেসনে ম্যাটেরিয়াল আপলোডের অনুমতি নেই।');
        }

        // If client submitted link payload to this endpoint
        if ($request->input('type') === 'link' || $request->filled('link_url') || $request->filled('url')) {
            return $this->storeLink($request, $lesson);
        }

        $request->validate([
            'file' => [
                'required',
                'file',
                'max:51200', // 50MB max
                'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,zip,jpg,jpeg,png,webp',
            ],
            'available_at' => ['nullable', 'date'],
        ]);

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());
        $fileSize = $file->getSize();

        // Store in private storage directory
        $path = $file->store('private/attachments');

        $attachment = $lesson->attachments()->create([
            'file_name' => $originalName,
            'file_type' => $extension ?: 'file',
            'file_size' => $fileSize,
            'file_path' => $path,
            'is_private' => true,
            'available_at' => $this->parseAvailableAt($request->input('available_at')),
        ]);

        return response()->json([
            'message' => 'ফাইল সফলভাবে আপলোড হয়েছে।',
            'attachment' => $attachment,
        ], 201);
    }

    /**
     * Store an external link (Google Drive, Docs, etc.) as study material.
     */
    public function storeLink(Request $request, Lesson $lesson): JsonResponse
    {
        $user = auth()->user();
        if (! $this->canManageLesson($user, $lesson)) {
            abort(403, 'এই লেসনে ম্যাটেরিয়াল যুক্ত করার অনুমতি নেই।');
        }

        $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'url' => ['required', 'url', 'max:2000'],
            'available_at' => ['nullable', 'date'],
        ]);

        $url = trim($request->input('url'));
        $title = trim($request->input('title'));

        // Detect type (Google Drive, Google Docs, PDF, or general web link)
        $fileType = 'link';
        if (str_contains($url, 'drive.google.com') || str_contains($url, 'docs.google.com')) {
            $fileType = 'google_drive';
        } elseif (preg_match('/\.(pdf)$/i', parse_url($url, PHP_URL_PATH) ?? '')) {
            $fileType = 'pdf';
        }

        $attachment = $lesson->attachments()->create([
            'file_name' => $title,
            'file_type' => $fileType,
            'file_size' => 0,
            'file_path' => $url,
            'is_private' => false,
            'available_at' => $this->parseAvailableAt($request->input('available_at')),
        ]);

        return response()->json([
            'message' => 'স্টাডি ম্যাটেরিয়াল লিংক সফলভাবে যুক্ত হয়েছে।',
            'attachment' => $attachment,
        ], 201);
    }

    /**
     * Update or clear the release schedule of an existing lesson attachment.
     */
    public function updateSchedule(Request $request, LessonAttachment $attachment): JsonResponse
    {
        $user = auth()->user();
        if (! $this->canManageLesson($user, $attachment->lesson)) {
            abort(403, 'এই ম্যাটেরিয়ালের সিডিউল পরিবর্তনের অনুমতি নেই।');
        }

        $validated = $request->validate([
            'available_at' => ['nullable', 'date'],
        ]);

        $attachment->update([
            'available_at' => $this->parseAvailableAt($validated['available_at'] ?? null),
        ]);

        return response()->json([
            'message' => $attachment->available_at
                ? 'স্টাডি ম্যাটেরিয়ালের প্রকাশের সময় সফলভাবে সিডিউল করা হয়েছে।'
                : 'স্টাডি ম্যাটেরিয়ালের সিডিউল সরানো হয়েছে।',
            'attachment' => $attachment->fresh(),
        ]);
    }

    /**
     * Delete an attachment.
     */
    public function delete(LessonAttachment $attachment): JsonResponse
    {
        $user = auth()->user();
        if (! $this->canManageLesson($user, $attachment->lesson)) {
            abort(403, 'এই ম্যাটেরিয়াল মুছে ফেলার অনুমতি নেই।');
        }

        // Only delete from storage if it's a locally stored file (not external link)
        $isExternal = str_starts_with($attachment->file_path, 'http://') || str_starts_with($attachment->file_path, 'https://');
        if (! $isExternal && Storage::exists($attachment->file_path)) {
            Storage::delete($attachment->file_path);
        }

        $attachment->delete();

        return response()->json([
            'message' => 'ম্যাটেরিয়াল সফলভাবে মুছে ফেলা হয়েছে।',
        ]);
    }

    /**
     * Download or redirect to attachment (enforcing auth, enrollment, and release schedule).
     */
    public function download(Request $request, LessonAttachment $attachment): StreamedResponse|BinaryFileResponse|RedirectResponse|JsonResponse
    {
        // 1. Resolve authenticated user from Bearer header or query token FIRST
        $user = auth('sanctum')->user() ?? auth()->user();
        if (! $user && $request->filled('token')) {
            $personalToken = PersonalAccessToken::findToken((string) $request->query('token'));
            if ($personalToken && $personalToken->tokenable) {
                $user = $personalToken->tokenable;
            }
        }

        $lesson = $attachment->lesson;
        $courseIds = $lesson->allCourseIds();
        $courses = ! empty($courseIds) ? Course::whereIn('id', $courseIds)->get() : collect();

        $isAdminOrTeacher = false;
        $canAccess = false;
        if ($user) {
            if ($user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard())) {
                $isAdminOrTeacher = true;
                $canAccess = true;
            } elseif ($user->isTeacher() && $courses->contains(fn (Course $c) => $c->isAssignedTeacher($user->id))) {
                $isAdminOrTeacher = true;
                $canAccess = true;
            } else {
                foreach ($courseIds as $cid) {
                    if ($user->isEnrolledIn($cid)) {
                        $canAccess = true;
                        break;
                    }
                }
            }
        }
        if ($lesson->is_preview) {
            $canAccess = true;
        }

        if (! $canAccess) {
            abort(403, 'এই স্টাডি ম্যাটেরিয়াল ডাউনলোড করার জন্য আপনাকে কোর্সে এনরোল থাকতে হবে।');
        }

        // 2. Enforce scheduled release lock before serving either external links OR local files
        $effectiveAvailableAt = $attachment->effectiveAvailableAt();
        if ($effectiveAvailableAt && $effectiveAvailableAt->isFuture() && ! $isAdminOrTeacher) {
            return response()->json([
                'message' => 'এই স্টাডি ম্যাটেরিয়ালটি নির্ধারিত সময়ের আগে ডাউনলোড করা যাবে না।',
                'is_locked' => true,
                'available_at' => $effectiveAvailableAt->toISOString(),
            ], 403);
        }

        // 3. External link or Google Drive redirect (only after passing auth + schedule checks)
        if (str_starts_with($attachment->file_path, 'http://') || str_starts_with($attachment->file_path, 'https://')) {
            return redirect()->away($attachment->file_path);
        }

        if (! Storage::exists($attachment->file_path)) {
            abort(404, 'ফাইলটি স্টোরেজে খুঁজে পাওয়া যায়নি।');
        }

        return Storage::download($attachment->file_path, $attachment->file_name);
    }

    protected function parseAvailableAt(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        $tz = config('app.timezone', 'Asia/Dhaka');

        return Carbon::parse($value, $tz)->setTimezone($tz);
    }
}
