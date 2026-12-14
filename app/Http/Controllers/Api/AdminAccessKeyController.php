<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AdminAccessKeyController extends Controller
{
    /**
     * Defensive self-healing schema helper ensuring profile_link columns exist
     */
    public static function ensureColumnsExist(): void
    {
        if (Schema::hasTable('enrollments') && !Schema::hasColumn('enrollments', 'profile_link')) {
            try {
                Schema::table('enrollments', function (Blueprint $table) {
                    $table->string('profile_link', 500)->nullable()->after('access_key');
                    $table->timestamp('access_key_verified_at')->nullable()->after('profile_link');
                    $table->unsignedBigInteger('access_key_verified_by')->nullable()->after('access_key_verified_at');
                });
            } catch (\Throwable $e) {}
        }
    }

    /**
     * Get courses with enrolled student count for Access Key view
     */
    public function courses(Request $request): JsonResponse
    {
        self::ensureColumnsExist();

        $query = Course::select(['id', 'title', 'slug', 'thumbnail', 'price', 'status'])
            ->withCount(['enrollments' => function ($q) {
                $q->where('status', Enrollment::STATUS_ACTIVE);
            }]);

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where('title', 'like', "%{$search}%");
        }

        $courses = $query->latest()->get();

        return response()->json([
            'courses' => $courses,
        ]);
    }

    /**
     * Get students and their access keys for a specific course
     */
    public function courseStudents(Request $request, $courseId): JsonResponse
    {
        self::ensureColumnsExist();

        $course = Course::findOrFail($courseId);

        $query = Enrollment::with(['user:id,name,phone,email,registration_number,status'])
            ->where('course_id', $course->id)
            ->where('status', Enrollment::STATUS_ACTIVE);

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('access_key', 'like', "%{$search}%")
                  ->orWhere('profile_link', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%")
                         ->orWhere('registration_number', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('status_filter')) {
            $filter = $request->input('status_filter');
            if ($filter === 'verified' || $filter === 'used') {
                $query->whereNotNull('profile_link')->where('profile_link', '!=', '');
            } elseif ($filter === 'available' || $filter === 'unverified') {
                $query->where(function ($q) {
                    $q->whereNull('profile_link')->orWhere('profile_link', '');
                });
            }
        }

        $perPage = (int) $request->get('per_page', 50);
        $paginated = $query->latest('enrolled_at')->paginate($perPage);

        // Ensure every enrolled student record has an access_key generated
        $students = collect($paginated->items())->map(function ($enrollment) {
            $key = $enrollment->getOrGenerateAccessKey();
            $isVerified = !empty($enrollment->profile_link);

            return [
                'enrollment_id' => $enrollment->id,
                'user_id' => $enrollment->user_id,
                'user' => $enrollment->user,
                'access_key' => $key,
                'profile_link' => $enrollment->profile_link,
                'is_verified' => $isVerified,
                'verified_at' => $enrollment->access_key_verified_at ? $enrollment->access_key_verified_at->toIso8601String() : null,
                'enrolled_at' => $enrollment->enrolled_at ? $enrollment->enrolled_at->toIso8601String() : null,
                'status' => $enrollment->status,
            ];
        });

        $totalActive = $course->enrollments()->where('status', Enrollment::STATUS_ACTIVE)->count();
        $verifiedCount = $course->enrollments()->where('status', Enrollment::STATUS_ACTIVE)->whereNotNull('profile_link')->where('profile_link', '!=', '')->count();

        return response()->json([
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'thumbnail' => $course->thumbnail,
                'total_enrolled' => $totalActive,
                'verified_count' => $verifiedCount,
                'available_count' => $totalActive - $verifiedCount,
            ],
            'students' => $students,
            'pagination' => [
                'total' => $paginated->total(),
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
            ],
        ]);
    }

    /**
     * Direct verification by searching an Access Key
     */
    public function verify(Request $request): JsonResponse
    {
        $request->validate([
            'key' => ['required', 'string'],
        ]);

        self::ensureColumnsExist();

        $key = trim($request->input('key'));

        $enrollment = Enrollment::with([
            'user:id,name,phone,email,registration_number,status',
            'course:id,title,slug,thumbnail',
        ])
        ->where('access_key', $key)
        ->first();

        if (!$enrollment) {
            return response()->json([
                'found' => false,
                'message' => 'প্রদত্ত অ্যাক্সেস কি (Access Key) দিয়ে কোনো শিক্ষার্থী বা এনরোলমেন্ট পাওয়া যায়নি।',
            ], 404);
        }

        $isUsed = !empty($enrollment->profile_link);

        return response()->json([
            'found' => true,
            'enrollment_id' => $enrollment->id,
            'access_key' => $enrollment->access_key,
            'is_used' => $isUsed,
            'status' => $isUsed ? 'already_used' : 'available',
            'status_label' => $isUsed ? 'Already Used (ইতিমধ্যে ব্যবহৃত)' : 'Available (ব্যবহারের জন্য প্রস্তুত)',
            'profile_link' => $enrollment->profile_link,
            'verified_at' => $enrollment->access_key_verified_at ? $enrollment->access_key_verified_at->toIso8601String() : null,
            'user' => $enrollment->user,
            'course' => $enrollment->course,
            'enrolled_at' => $enrollment->enrolled_at ? $enrollment->enrolled_at->toIso8601String() : null,
        ]);
    }

    /**
     * Link/verify profile link to an access key
     */
    public function linkProfile(Request $request, $enrollmentId): JsonResponse
    {
        $request->validate([
            'profile_link' => ['required', 'string', 'max:500'],
        ]);

        self::ensureColumnsExist();

        $enrollment = Enrollment::with(['user:id,name,phone,email', 'course:id,title'])->findOrFail($enrollmentId);

        $profileLink = trim($request->input('profile_link'));

        $enrollment->update([
            'profile_link' => $profileLink,
            'access_key_verified_at' => now(),
            'access_key_verified_by' => $request->user()?->id,
        ]);

        return response()->json([
            'message' => 'প্রোফাইল লিংক সফলভাবে যুক্ত ও ভেরিফাই করা হয়েছে!',
            'enrollment_id' => $enrollment->id,
            'access_key' => $enrollment->access_key,
            'profile_link' => $enrollment->profile_link,
            'is_used' => true,
            'status' => 'already_used',
            'verified_at' => $enrollment->access_key_verified_at->toIso8601String(),
        ]);
    }

    /**
     * Remove/unlink profile link from an access key
     */
    public function unlinkProfile($enrollmentId): JsonResponse
    {
        self::ensureColumnsExist();

        $enrollment = Enrollment::findOrFail($enrollmentId);

        $enrollment->update([
            'profile_link' => null,
            'access_key_verified_at' => null,
            'access_key_verified_by' => null,
        ]);

        return response()->json([
            'message' => 'প্রোফাইল লিংক বাতিল করা হয়েছে এবং কিটি পুনরায় ব্যবহারের উপযোগী করা হয়েছে।',
            'enrollment_id' => $enrollment->id,
            'access_key' => $enrollment->access_key,
            'profile_link' => null,
            'is_used' => false,
            'status' => 'available',
        ]);
    }

    /**
     * Regenerate access key for a specific enrollment
     */
    public function regenerate($enrollmentId): JsonResponse
    {
        $enrollment = Enrollment::with(['user:id,name', 'course:id,title'])->findOrFail($enrollmentId);

        $newKey = Enrollment::generateUniqueAccessKey();
        $enrollment->update([
            'access_key' => $newKey,
        ]);

        return response()->json([
            'message' => 'অ্যাক্সেস কি সফলভাবে রি-জেনারেট করা হয়েছে!',
            'access_key' => $newKey,
        ]);
    }
}
