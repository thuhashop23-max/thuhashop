<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminCourseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Course::query()
            ->with(['instructors:id,name,email', 'categories:id,name'])
            ->withCount(['lessons', 'enrollments']);

        if ($request->status === 'trashed' || $request->boolean('trashed')) {
            $query->onlyTrashed();
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('short_description', 'like', "%{$search}%")
                  ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        $perPage = max(1, min(500, $request->integer('per_page', 25)));
        $courses = $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($courses);
    }

    public function store(Request $request): JsonResponse
    {
        Course::ensureFaqsColumnExists();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:courses,slug'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'sale_price' => ['nullable', 'numeric', 'min:0', 'lte:price'],
            'thumbnail' => ['nullable', 'string'],
            'is_featured' => ['nullable', 'boolean'],
            'status' => ['required', 'in:draft,published,archived'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['exists:categories,id'],
            'instructor_ids' => ['nullable', 'array'],
            'instructor_ids.*' => ['exists:users,id'],
            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'max:500'],
            'faqs' => ['nullable', 'array'],
            'faqs.*.question' => ['nullable', 'string', 'max:500'],
            'faqs.*.answer' => ['nullable', 'string', 'max:5000'],
            'fake_enrollment_count' => ['nullable', 'integer', 'min:0'],
            'class_starts_at' => ['nullable', 'string', 'max:100'],
            'action_buttons' => ['nullable', 'array'],
            'enrolled_action_buttons' => ['nullable', 'array'],
            'enable_discount_timer' => ['nullable', 'boolean'],
            'coupon_code' => ['nullable', 'string', 'max:100'],
            'coupon_discount_text' => ['nullable', 'string', 'max:100'],
            'discount_deadline' => ['nullable', 'date'],
            'how_to_buy_url' => ['nullable', 'string', 'max:500'],
        ], [
            'sale_price.lte' => 'অফার মূল্য অবশ্যই রেগুলার মূল্যের সমান বা কম হতে হবে।',
        ]);

        $slug = ! empty($validated['slug']) ? Str::slug($validated['slug']) : Str::slug($validated['title']);
        $originalSlug = $slug;
        $counter = 1;
        while (Course::where('slug', $slug)->exists()) {
            $slug = "{$originalSlug}-{$counter}";
            $counter++;
        }

        $course = Course::create([
            'title' => $validated['title'],
            'slug' => $slug,
            'short_description' => $validated['short_description'] ?? null,
            'description' => $validated['description'] ?? null,
            'price' => (float) $validated['price'],
            'sale_price' => isset($validated['sale_price']) && $validated['sale_price'] !== '' ? (float) $validated['sale_price'] : null,
            'thumbnail' => $validated['thumbnail'] ?? null,
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'features' => $validated['features'] ?? null,
            'faqs' => $this->normalizeFaqs($validated['faqs'] ?? null),
            'fake_enrollment_count' => isset($validated['fake_enrollment_count']) ? (int) $validated['fake_enrollment_count'] : 0,
            'class_starts_at' => $validated['class_starts_at'] ?? null,
            'action_buttons' => $validated['action_buttons'] ?? null,
            'enrolled_action_buttons' => $validated['enrolled_action_buttons'] ?? null,
            'enable_discount_timer' => (bool) ($validated['enable_discount_timer'] ?? false),
            'coupon_code' => ! empty($validated['coupon_code']) ? strtoupper(trim($validated['coupon_code'])) : null,
            'coupon_discount_text' => $validated['coupon_discount_text'] ?? null,
            'discount_deadline' => $validated['discount_deadline'] ?? null,
            'how_to_buy_url' => $validated['how_to_buy_url'] ?? null,
            'status' => $validated['status'],
        ]);

        if (! empty($validated['category_ids'])) {
            $course->categories()->sync($validated['category_ids']);
        }

        if (! empty($validated['instructor_ids'])) {
            $course->instructors()->sync($validated['instructor_ids']);
            $course->update(['instructor_id' => $validated['instructor_ids'][0]]);
        } elseif ($request->user()) {
            $course->instructors()->sync([$request->user()->id]);
            $course->update(['instructor_id' => $request->user()->id]);
        }

        AuditLog::log('course_created', 'Course', $course->id, null, $course->toArray());

        return response()->json([
            'message' => 'কোর্স সফলভাবে তৈরি হয়েছে।',
            'course' => $course->load(['instructors', 'categories']),
        ], 201);
    }

    public function show(Course $course): JsonResponse
    {
        Course::ensureFaqsColumnExists();

        return response()->json([
            'course' => $course->load(['instructors.teacherProfile', 'instructor.teacherProfile', 'categories:id,name', 'sections.lessons.attachments']),
        ]);
    }

    public function update(Request $request, Course $course): JsonResponse
    {
        Course::ensureFaqsColumnExists();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:courses,slug,' . $course->id],
            'short_description' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'sale_price' => ['nullable', 'numeric', 'min:0', 'lte:price'],
            'thumbnail' => ['nullable', 'string'],
            'is_featured' => ['nullable', 'boolean'],
            'status' => ['required', 'in:draft,published,archived'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['exists:categories,id'],
            'instructor_ids' => ['nullable', 'array'],
            'instructor_ids.*' => ['exists:users,id'],
            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'max:500'],
            'faqs' => ['nullable', 'array'],
            'faqs.*.question' => ['nullable', 'string', 'max:500'],
            'faqs.*.answer' => ['nullable', 'string', 'max:5000'],
            'fake_enrollment_count' => ['nullable', 'integer', 'min:0'],
            'class_starts_at' => ['nullable', 'string', 'max:100'],
            'action_buttons' => ['nullable', 'array'],
            'enrolled_action_buttons' => ['nullable', 'array'],
            'enable_discount_timer' => ['nullable', 'boolean'],
            'coupon_code' => ['nullable', 'string', 'max:100'],
            'coupon_discount_text' => ['nullable', 'string', 'max:100'],
            'discount_deadline' => ['nullable', 'date'],
            'how_to_buy_url' => ['nullable', 'string', 'max:500'],
        ], [
            'sale_price.lte' => 'অফার মূল্য অবশ্যই রেগুলার মূল্যের সমান বা কম হতে হবে।',
        ]);

        $oldValues = $course->toArray();

        $course->update([
            'title' => $validated['title'],
            'slug' => ! empty($validated['slug']) ? Str::slug($validated['slug']) : $course->slug,
            'short_description' => $validated['short_description'] ?? null,
            'description' => $validated['description'] ?? null,
            'price' => (float) $validated['price'],
            'sale_price' => isset($validated['sale_price']) && $validated['sale_price'] !== '' ? (float) $validated['sale_price'] : null,
            'thumbnail' => $validated['thumbnail'] ?? $course->thumbnail,
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'features' => $validated['features'] ?? null,
            'faqs' => $this->normalizeFaqs($validated['faqs'] ?? null),
            'fake_enrollment_count' => isset($validated['fake_enrollment_count']) ? (int) $validated['fake_enrollment_count'] : 0,
            'class_starts_at' => $validated['class_starts_at'] ?? null,
            'action_buttons' => $validated['action_buttons'] ?? null,
            'enrolled_action_buttons' => $validated['enrolled_action_buttons'] ?? null,
            'enable_discount_timer' => (bool) ($validated['enable_discount_timer'] ?? false),
            'coupon_code' => ! empty($validated['coupon_code']) ? strtoupper(trim($validated['coupon_code'])) : null,
            'coupon_discount_text' => $validated['coupon_discount_text'] ?? null,
            'discount_deadline' => $validated['discount_deadline'] ?? null,
            'how_to_buy_url' => $validated['how_to_buy_url'] ?? null,
            'status' => $validated['status'],
        ]);

        if (isset($validated['category_ids'])) {
            $course->categories()->sync($validated['category_ids']);
        }

        if (isset($validated['instructor_ids'])) {
            $course->instructors()->sync($validated['instructor_ids']);
            if (! empty($validated['instructor_ids'])) {
                $course->update(['instructor_id' => $validated['instructor_ids'][0]]);
            }
        }

        AuditLog::log('course_updated', 'Course', $course->id, $oldValues, $course->toArray());

        return response()->json([
            'message' => 'কোর্স সফলভাবে আপডেট করা হয়েছে।',
            'course' => $course->fresh(['instructors', 'categories']),
        ]);
    }

    /**
     * Filter and trim admin-authored FAQ pairs cleanly.
     *
     * @param  array<int, array<string, mixed>>|null  $faqs
     * @return array<int, array{question: string, answer: string}>|null
     */
    protected function normalizeFaqs(?array $faqs): ?array
    {
        if (empty($faqs)) {
            return null;
        }

        $normalized = [];
        foreach ($faqs as $item) {
            if (! is_array($item)) {
                continue;
            }
            $question = trim((string) ($item['question'] ?? ''));
            $answer = trim((string) ($item['answer'] ?? ''));
            if ($question !== '' && $answer !== '') {
                $normalized[] = [
                    'question' => $question,
                    'answer' => $answer,
                ];
            }
        }

        return empty($normalized) ? null : $normalized;
    }

    public function updateStatus(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:published,draft,archived,trashed'],
        ]);

        $course = Course::withTrashed()->findOrFail($id);
        $nextStatus = $validated['status'];
        $oldValues = $course->toArray();

        if ($nextStatus === 'trashed') {
            if (! $course->trashed()) {
                $course->delete();
                AuditLog::log('course_trashed', 'Course', $course->id, $oldValues, null);
            }

            return response()->json([
                'message' => 'কোর্সটি ট্র্যাশে সরানো হয়েছে।',
                'status' => 'trashed',
                'course' => $course->fresh(['instructors', 'categories']),
            ]);
        }

        if ($course->trashed()) {
            $course->restore();
        }

        $course->update(['status' => $nextStatus]);
        AuditLog::log('course_status_updated', 'Course', $course->id, $oldValues, ['status' => $nextStatus]);

        return response()->json([
            'message' => 'কোর্সের স্ট্যাটাস আপডেট করা হয়েছে।',
            'status' => $nextStatus,
            'course' => $course->fresh(['instructors', 'categories']),
        ]);
    }

    public function destroy(Course $course): JsonResponse
    {
        $oldValues = $course->toArray();
        $course->delete();

        AuditLog::log('course_trashed', 'Course', $course->id, $oldValues, null);

        return response()->json([
            'message' => 'কোর্সটি ট্র্যাশে সরানো হয়েছে। প্রয়োজনে ট্র্যাশ থেকে পুনরুদ্ধার করা যাবে।',
        ]);
    }

    public function restore($id): JsonResponse
    {
        $course = Course::onlyTrashed()->findOrFail($id);
        $course->restore();

        AuditLog::log('course_restored', 'Course', $course->id, null, $course->toArray());

        return response()->json([
            'message' => 'কোর্সটি সফলভাবে পুনরুদ্ধার করা হয়েছে।',
            'course' => $course,
        ]);
    }

    public function forceDelete($id): JsonResponse
    {
        $course = Course::onlyTrashed()->findOrFail($id);
        $oldValues = $course->toArray();

        // Detach relations safely
        $course->instructors()->detach();
        $course->categories()->detach();
        if (method_exists($course, 'bundles')) {
            $course->bundles()->detach();
        }
        $course->forceDelete();

        AuditLog::log('course_permanently_deleted', 'Course', $id, $oldValues, null);

        return response()->json([
            'message' => 'কোর্সটি স্থায়ীভাবে মুছে ফেলা হয়েছে।',
        ]);
    }

    public function bulkAction(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_ids' => ['required', 'array', 'min:1'],
            'course_ids.*' => ['integer'],
            'action' => ['required', 'in:published,draft,archived,trashed,restore,force_delete'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['course_ids'])));
        $action = $validated['action'];
        $affected = 0;

        if ($action === 'trashed') {
            $courses = Course::whereIn('id', $ids)->get();
            foreach ($courses as $course) {
                $course->delete();
                $affected++;
            }
            $message = "{$affected}টি কোর্স ট্র্যাশে সরানো হয়েছে।";
        } elseif ($action === 'restore') {
            $courses = Course::onlyTrashed()->whereIn('id', $ids)->get();
            foreach ($courses as $course) {
                $course->restore();
                $affected++;
            }
            $message = "{$affected}টি কোর্স পুনরুদ্ধার করা হয়েছে।";
        } elseif ($action === 'force_delete') {
            $courses = Course::onlyTrashed()->whereIn('id', $ids)->get();
            foreach ($courses as $course) {
                $course->instructors()->detach();
                $course->categories()->detach();
                if (method_exists($course, 'bundles')) {
                    $course->bundles()->detach();
                }
                $course->forceDelete();
                $affected++;
            }
            $message = "{$affected}টি কোর্স স্থায়ীভাবে মুছে ফেলা হয়েছে।";
        } else {
            $courses = Course::withTrashed()->whereIn('id', $ids)->get();
            foreach ($courses as $course) {
                if ($course->trashed()) {
                    $course->restore();
                }
                $course->update(['status' => $action]);
                $affected++;
            }
            $label = match ($action) {
                'published' => 'Published',
                'draft' => 'Draft',
                'archived' => 'Archived',
                default => $action,
            };
            $message = "{$affected}টি কোর্সের স্ট্যাটাস '{$label}' করা হয়েছে।";
        }

        AuditLog::log('course_bulk_' . $action, 'Course', 0, null, [
            'course_ids' => $ids,
            'affected_count' => $affected,
            'action' => $action,
        ]);

        return response()->json([
            'message' => $message,
            'affected_count' => $affected,
            'action' => $action,
        ]);
    }

    public function teachersList(): JsonResponse
    {
        $teachers = User::whereIn('role', [User::ROLE_TEACHER, User::ROLE_ADMIN])
            ->where('status', User::STATUS_ACTIVE)
            ->select('id', 'name', 'phone', 'email', 'role')
            ->orderByRaw("CASE WHEN role = 'teacher' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        return response()->json($teachers);
    }
}
