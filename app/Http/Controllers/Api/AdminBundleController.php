<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseBundle;
use App\Services\BundleToCourseConverter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminBundleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        BundleToCourseConverter::ensureConvertedColumnExists();

        $query = CourseBundle::with(['courses:id,title,price,sale_price,thumbnail', 'courses.categories:id,name']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where('title', 'like', "%{$search}%")
                  ->orWhere('short_description', 'like', "%{$search}%");
        }

        if ($request->status === 'trashed' || $request->boolean('trashed')) {
            $query->onlyTrashed();
        } elseif ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        $bundles = $query->latest()->paginate($request->integer('per_page', 50));

        return response()->json($bundles);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:course_bundles,slug'],
            'thumbnail' => ['nullable', 'string', 'max:1000'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string'],
            'regular_price' => ['required', 'numeric', 'min:0'],
            'sale_price' => ['required', 'numeric', 'min:0'],
            'status' => ['required', 'in:draft,published'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['exists:courses,id'],
        ]);

        if (empty($validated['slug'])) {
            $baseSlug = Str::slug($validated['title']) ?: 'bundle';
            $slug = $baseSlug;
            $counter = 1;
            while (CourseBundle::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $counter++;
            }
            $validated['slug'] = $slug;
        }

        $bundle = CourseBundle::create([
            'title' => $validated['title'],
            'slug' => $validated['slug'],
            'thumbnail' => $validated['thumbnail'] ?? null,
            'short_description' => $validated['short_description'] ?? null,
            'description' => $validated['description'] ?? null,
            'regular_price' => $validated['regular_price'],
            'sale_price' => $validated['sale_price'],
            'status' => $validated['status'],
        ]);

        if (! empty($validated['course_ids'])) {
            $syncData = [];
            foreach ($validated['course_ids'] as $idx => $cid) {
                $syncData[$cid] = ['sort_order' => $idx + 1];
            }
            $bundle->courses()->sync($syncData);
        }

        $bundle->load(['courses:id,title,price,sale_price,thumbnail', 'courses.categories:id,name']);

        return response()->json([
            'message' => 'Course bundle created successfully.',
            'bundle' => $bundle,
        ], 201);
    }

    public function show(CourseBundle $bundle): JsonResponse
    {
        $bundle->load(['courses:id,title,price,sale_price,thumbnail', 'courses.categories:id,name']);

        return response()->json($bundle);
    }

    public function update(Request $request, CourseBundle $bundle): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:course_bundles,slug,' . $bundle->id],
            'thumbnail' => ['nullable', 'string', 'max:1000'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string'],
            'regular_price' => ['required', 'numeric', 'min:0'],
            'sale_price' => ['required', 'numeric', 'min:0'],
            'status' => ['required', 'in:draft,published'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['exists:courses,id'],
        ]);

        $bundle->update([
            'title' => $validated['title'],
            'slug' => $validated['slug'] ?? $bundle->slug,
            'thumbnail' => $validated['thumbnail'] ?? null,
            'short_description' => $validated['short_description'] ?? null,
            'description' => $validated['description'] ?? null,
            'regular_price' => $validated['regular_price'],
            'sale_price' => $validated['sale_price'],
            'status' => $validated['status'],
        ]);

        if (array_key_exists('course_ids', $validated)) {
            $syncData = [];
            foreach ($validated['course_ids'] ?? [] as $idx => $cid) {
                $syncData[$cid] = ['sort_order' => $idx + 1];
            }
            $bundle->courses()->sync($syncData);
        }

        $bundle->load(['courses:id,title,price,sale_price,thumbnail', 'courses.categories:id,name']);

        return response()->json([
            'message' => 'Course bundle updated successfully.',
            'bundle' => $bundle,
        ]);
    }

    public function destroy(CourseBundle $bundle): JsonResponse
    {
        $bundle->delete();

        return response()->json([
            'message' => 'কোর্স বান্ডেলটি ট্র্যাশে সরানো হয়েছে। প্রয়োজনে ট্র্যাশ থেকে পুনরুদ্ধার করা যাবে।',
        ]);
    }

    public function restore($id): JsonResponse
    {
        $bundle = CourseBundle::onlyTrashed()->findOrFail($id);
        $bundle->restore();

        return response()->json([
            'message' => 'কোর্স বান্ডেলটি সফলভাবে পুনরুদ্ধার করা হয়েছে।',
            'bundle' => $bundle,
        ]);
    }

    public function forceDelete($id): JsonResponse
    {
        $bundle = CourseBundle::onlyTrashed()->findOrFail($id);
        $bundle->courses()->detach();
        $bundle->forceDelete();

        return response()->json([
            'message' => 'কোর্স বান্ডেলটি স্থায়ীভাবে মুছে ফেলা হয়েছে।',
        ]);
    }

    /**
     * Bundle Builder: Add course to bundle in real time.
     */
    public function addCourse(Request $request, CourseBundle $bundle): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'exists:courses,id'],
        ]);

        $courseId = $validated['course_id'];
        if (! $bundle->courses()->where('courses.id', $courseId)->exists()) {
            $maxOrder = (int) $bundle->courses()->max('bundle_courses.sort_order');
            $bundle->courses()->attach($courseId, ['sort_order' => $maxOrder + 1]);
        }

        $bundle->load(['courses:id,title,price,sale_price,thumbnail', 'courses.categories:id,name']);

        return response()->json([
            'message' => 'Course added to bundle successfully.',
            'bundle' => $bundle,
        ]);
    }

    /**
     * Bundle Builder: Remove course from bundle in real time.
     */
    public function removeCourse(CourseBundle $bundle, Course $course): JsonResponse
    {
        $bundle->courses()->detach($course->id);
        $bundle->load(['courses:id,title,price,sale_price,thumbnail', 'courses.categories:id,name']);

        return response()->json([
            'message' => 'Course removed from bundle.',
            'bundle' => $bundle,
        ]);
    }

    /**
     * Bundle Builder: Reorder courses inside bundle.
     */
    public function reorderCourses(Request $request, CourseBundle $bundle): JsonResponse
    {
        $validated = $request->validate([
            'course_ids' => ['required', 'array'],
            'course_ids.*' => ['exists:courses,id'],
        ]);

        foreach ($validated['course_ids'] as $index => $courseId) {
            $bundle->courses()->updateExistingPivot($courseId, ['sort_order' => $index + 1]);
        }

        $bundle->load(['courses:id,title,price,sale_price,thumbnail', 'courses.categories:id,name']);

        return response()->json([
            'message' => 'Bundle courses reordered successfully.',
            'bundle' => $bundle,
        ]);
    }

    /**
     * Get courses available to be added to this bundle (excluding already included ones).
     */
    public function availableCourses(Request $request, CourseBundle $bundle): JsonResponse
    {
        $existingCourseIds = $bundle->courses()->pluck('courses.id')->toArray();

        $query = Course::query()
            ->whereNotIn('id', $existingCourseIds)
            ->with('categories:id,name');

        if ($request->filled('search')) {
            $query->where('title', 'like', "%{$request->search}%");
        }

        $courses = $query->select('id', 'title', 'price', 'sale_price', 'thumbnail', 'status')
            ->orderBy('title')
            ->limit(30)
            ->get();

        return response()->json($courses);
    }

    /**
     * Get published bundles for public homepage showcase
     */
    public function publicBundles(Request $request): JsonResponse
    {
        $bundles = CourseBundle::where('status', 'published')
            ->with(['courses:id,title,price,sale_price,thumbnail'])
            ->withCount('courses')
            ->latest()
            ->take(6)
            ->get();

        return response()->json(['bundles' => $bundles]);
    }

    /**
     * Convert all non-trashed bundles into standalone courses (idempotent).
     * When `trash_after_convert` is true, each verified converted bundle is safely moved to Trash.
     */
    public function convertAllToCourses(Request $request, BundleToCourseConverter $converter): JsonResponse
    {
        $results = $converter->convertAll();
        $trashedCount = 0;

        if ($request->boolean('trash_after_convert')) {
            foreach ($results as $r) {
                if (! empty($r['course_id']) && Course::where('id', $r['course_id'])->exists()) {
                    $bundle = CourseBundle::find($r['bundle_id']);
                    if ($bundle) {
                        $bundle->delete();
                        $trashedCount++;
                    }
                }
            }
        }

        $message = $request->boolean('trash_after_convert')
            ? count($results) . "টি বান্ডেল কোর্সে রূপান্তর করে {$trashedCount}টি বান্ডেল ট্র্যাশে পাঠানো হয়েছে।"
            : count($results) . 'টি বান্ডেল সফলভাবে কোর্সে রূপান্তর/সিঙ্ক করা হয়েছে।';

        return response()->json([
            'message' => $message,
            'trashed_count' => $trashedCount,
            'results' => $results,
        ]);
    }

    /**
     * Convert a single bundle into a standalone course (idempotent).
     */
    public function convertToCourse(CourseBundle $bundle, BundleToCourseConverter $converter): JsonResponse
    {
        $result = $converter->convert($bundle);

        return response()->json([
            'message' => 'বান্ডেলটি সফলভাবে কোর্সে রূপান্তর/সিঙ্ক করা হয়েছে।',
            'result' => $result,
        ]);
    }
}

