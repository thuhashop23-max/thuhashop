<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Lesson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PublicCourseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(200, $request->integer('per_page', 12)));
        $search = trim((string) $request->input('search', ''));
        $year = trim((string) $request->input('year', ''));
        if (!preg_match('/^\d{4}$/', $year)) {
            $year = '';
        }

        $runQuery = function () use ($request, $perPage, $search, $year) {
            $query = Course::query()
                ->with(['instructors.teacherProfile', 'instructor.teacherProfile', 'categories:id,name,slug'])
                ->withCount(['lessons', 'enrollments'])
                ->published();

            if ($request->filled('type')) {
                if ($request->type === 'free') {
                    $query->free();
                } elseif ($request->type === 'paid') {
                    $query->paid();
                }
            }

            if ($request->filled('category')) {
                $query->whereHas('categories', function ($q) use ($request) {
                    $q->where('slug', $request->category);
                });
            }

            if ($request->boolean('featured')) {
                $query->featured();
            }

            if ($year !== '') {
                $shortYear = substr($year, -2);
                $query->where(function ($q) use ($year, $shortYear) {
                    $q->where('title', 'like', "%{$year}%")
                      ->orWhere('title', 'like', "{$shortYear} %")
                      ->orWhere('title', 'like', "% {$shortYear}")
                      ->orWhere('title', 'like', "% {$shortYear} %")
                      ->orWhere('title', 'like', "%({$shortYear}%")
                      ->orWhere('title', 'like', "%-{$shortYear}%")
                      ->orWhere('title', 'like', "%'{$shortYear}%")
                      ->orWhere('title', 'like', "%{$shortYear})%")
                      ->orWhere('slug', 'like', "%{$year}%")
                      ->orWhere('slug', 'like', "%-{$shortYear}")
                      ->orWhere('slug', 'like', "%-{$shortYear}-%")
                      ->orWhere('short_description', 'like', "%{$year}%")
                      ->orWhere('short_description', 'like', "%HSC {$shortYear}%")
                      ->orWhere('short_description', 'like', "%HSC'{$shortYear}%")
                      ->orWhere('short_description', 'like', "%HSC-{$shortYear}%")
                      ->orWhere('short_description', 'like', "%Batch {$shortYear}%");
                });
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                      ->orWhere('short_description', 'like', "%{$search}%")
                      ->orWhere('slug', 'like', "%{$search}%");
                });
            }

            $paginator = $query->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate($perPage);

            $pageCourseIds = $paginator->getCollection()->pluck('id')->all();
            if (! empty($pageCourseIds)) {
                CourseSection::ensurePivotTableExists();
                $sharedCounts = DB::table('course_section_course as csc')
                    ->join('lessons as l', 'l.section_id', '=', 'csc.course_section_id')
                    ->whereIn('csc.course_id', $pageCourseIds)
                    ->selectRaw('csc.course_id, COUNT(DISTINCT l.id) as cnt')
                    ->groupBy('csc.course_id')
                    ->pluck('cnt', 'csc.course_id')
                    ->all();

                $paginator->getCollection()->transform(function (Course $c) use ($sharedCounts) {
                    $sharedCnt = (int) ($sharedCounts[$c->id] ?? 0);
                    if ($sharedCnt > (int) $c->lessons_count) {
                        $c->lessons_count = $sharedCnt;
                    }
                    return $c;
                });
            }

            return $paginator;
        };

        // Cache non-search catalog pages briefly with O(1) versioned invalidation
        if ($search === '') {
            $ver = (int) Cache::get('public_courses_cache_version', 1);
            $cacheKey = 'public_courses_v' . $ver . '_' . md5(json_encode([
                'type' => $request->input('type', ''),
                'category' => $request->input('category', ''),
                'year' => $year,
                'featured' => $request->boolean('featured'),
                'per_page' => $perPage,
                'page' => $request->integer('page', 1),
            ]));
            return response()->json(Cache::remember($cacheKey, 60, $runQuery));
        }

        return response()->json($runQuery());
    }

    public function show(string $slug): JsonResponse
    {
        Course::ensureFaqsColumnExists();

        $user = auth('sanctum')->user();

        $course = Course::where('slug', $slug)
            ->with([
                'instructors.teacherProfile',
                'instructor.teacherProfile',
                'categories:id,name,slug',
                'nexpilot' => function ($q) {
                    $q->select('id', 'course_id', 'title', 'price', 'short_description', 'is_active')
                      ->where('is_active', true);
                },
                'sections.lessons' => function ($q) {
                    $q->select('id', 'course_id', 'section_id', 'title', 'slug', 'duration_minutes', 'is_preview', 'sort_order')
                      ->orderBy('sort_order');
                },
            ])
            ->withCount(['lessons', 'enrollments'])
            ->firstOrFail();

        $isEnrolled = false;
        $accessKey = null;

        if ($user && $user->isEnrolledIn($course->id)) {
            $isEnrolled = true;
        }

        // Draft/archived courses are strictly hidden from public; only enrolled students, admins, and assigned teachers can view them
        if ($course->status !== Course::STATUS_PUBLISHED) {
            $canViewUnpublished = $isEnrolled
                || ($user && ($user->isAdmin() || (method_exists($user, 'canAccessAdminDashboard') && $user->canAccessAdminDashboard())))
                || ($user && $user->isTeacher() && $course->isAssignedTeacher($user->id));

            if (! $canViewUnpublished) {
                abort(404, 'কোর্সটি বর্তমানে পাওয়া যাচ্ছে না।');
            }
        }

        $allLessonCount = count($course->allLessonIds());
        if ($allLessonCount > (int) $course->lessons_count) {
            $course->lessons_count = $allLessonCount;
        }

        if ($isEnrolled) {
            $enrollment = $user->enrollments()
                ->where('course_id', $course->id)
                ->where('status', \App\Models\Enrollment::STATUS_ACTIVE)
                ->first();
            if ($enrollment) {
                $accessKey = $enrollment->getOrGenerateAccessKey();
            }
        }

        return response()->json([
            'course' => $course,
            'is_enrolled' => $isEnrolled,
            'access_key' => $accessKey,
        ]);
    }

    public function categories(): JsonResponse
    {
        $categories = Cache::remember('public_categories_with_counts_v1', 300, function () {
            return Category::withCount(['courses' => function ($q) {
                $q->published();
            }])->get();
        });

        return response()->json($categories);
    }
}
