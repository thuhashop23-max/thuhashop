<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SuccessShowcaseItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class SuccessShowcaseController extends Controller
{
    public function index(): JsonResponse
    {
        SuccessShowcaseItem::ensureTableAndSeedDefaults();

        $grouped = Cache::remember('public_success_showcase_v1', 60, function () {
            $items = SuccessShowcaseItem::where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            return [
                'testimonial' => $items->where('category', SuccessShowcaseItem::CATEGORY_TESTIMONIAL)->values()->all(),
                'review' => $items->where('category', SuccessShowcaseItem::CATEGORY_REVIEW)->values()->all(),
                'result' => $items->where('category', SuccessShowcaseItem::CATEGORY_RESULT)->values()->all(),
            ];
        });

        return response()->json($grouped);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        SuccessShowcaseItem::ensureTableAndSeedDefaults();

        $query = SuccessShowcaseItem::query();
        if ($request->filled('category') && in_array($request->category, SuccessShowcaseItem::CATEGORIES, true)) {
            $query->where('category', $request->category);
        }

        $items = $query->orderBy('category')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'items' => $items,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        SuccessShowcaseItem::ensureTableAndSeedDefaults();

        $validated = $this->validateItem($request);
        if (! isset($validated['sort_order'])) {
            $maxOrder = SuccessShowcaseItem::where('category', $validated['category'])->max('sort_order') ?? 0;
            $validated['sort_order'] = (int) $maxOrder + 1;
        }

        $item = SuccessShowcaseItem::create($validated);

        return response()->json([
            'message' => 'আইটেম সফলভাবে যুক্ত করা হয়েছে।',
            'item' => $item,
        ], 201);
    }

    public function update(Request $request, SuccessShowcaseItem $item): JsonResponse
    {
        SuccessShowcaseItem::ensureTableAndSeedDefaults();

        $validated = $this->validateItem($request);
        $item->update($validated);

        return response()->json([
            'message' => 'তথ্য সফলভাবে আপডেট করা হয়েছে।',
            'item' => $item->fresh(),
        ]);
    }

    public function destroy(SuccessShowcaseItem $item): JsonResponse
    {
        $item->delete();

        return response()->json([
            'message' => 'আইটেম সফলভাবে মুছে ফেলা হয়েছে।',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateItem(Request $request): array
    {
        $validated = $request->validate([
            'category' => ['required', 'string', Rule::in(SuccessShowcaseItem::CATEGORIES)],
            'title' => ['required', 'string', 'max:255'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'badge' => ['nullable', 'string', 'max:120'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'video_url' => ['nullable', 'string', 'max:500'],
            'quote' => ['nullable', 'string', 'max:3000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        return [
            'category' => $validated['category'],
            'title' => trim($validated['title']),
            'subtitle' => filled($validated['subtitle'] ?? null) ? trim((string) $validated['subtitle']) : null,
            'badge' => filled($validated['badge'] ?? null) ? trim((string) $validated['badge']) : null,
            'image_url' => filled($validated['image_url'] ?? null) ? trim((string) $validated['image_url']) : null,
            'video_url' => filled($validated['video_url'] ?? null) ? trim((string) $validated['video_url']) : null,
            'quote' => filled($validated['quote'] ?? null) ? trim((string) $validated['quote']) : null,
            'sort_order' => isset($validated['sort_order']) ? (int) $validated['sort_order'] : 0,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
        ];
    }
}
