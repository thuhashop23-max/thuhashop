<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\WebsiteSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SyncProgramMenuLinks extends Command
{
    protected $signature = 'header:sync-program-links';

    protected $description = 'Update EdGenie Programs header dropdown with direct real category links (HSC 25, HSC 26, HSC 27, HSC 28, DoctorWallah).';

    public function handle(): int
    {
        $setting = WebsiteSetting::first();
        if (! $setting) {
            $this->error('No WebsiteSetting row found.');
            return self::FAILURE;
        }

        $header = is_array($setting->header_settings) ? $setting->header_settings : [];
        $menuItems = isset($header['menu_items']) && is_array($header['menu_items']) ? $header['menu_items'] : [];

        // Build children from actual active categories (excluding free-courses/paid-courses pseudo-categories)
        $categories = Category::whereNotIn('slug', ['free-courses', 'paid-courses'])
            ->orderBy('name')
            ->get();

        // Preferred ordering: HSC 25, HSC 26..., HSC 27..., HSC 28..., then others
        $ordered = $categories->sortBy(function ($cat) {
            $n = strtolower($cat->name);
            if (str_contains($n, '25')) return '1_' . $n;
            if (str_contains($n, '26')) return '2_' . $n;
            if (str_contains($n, '27')) return '3_' . $n;
            if (str_contains($n, '28')) return '4_' . $n;
            return '9_' . $n;
        })->values();

        $children = [];
        foreach ($ordered as $idx => $cat) {
            $children[] = [
                'id' => '2-' . ($idx + 1),
                'label' => $cat->name,
                'label_en' => $cat->name,
                'url' => '/courses?category=' . $cat->slug,
            ];
        }

        $updated = false;
        foreach ($menuItems as &$item) {
            $label = (string) ($item['label'] ?? '');
            $labelEn = (string) ($item['label_en'] ?? '');
            if (
                ($item['id'] ?? '') === '2'
                || str_contains($label, 'প্রোগ্রাম')
                || str_contains(strtolower($labelEn), 'program')
            ) {
                $item['children'] = $children;
                $updated = true;
                break;
            }
        }
        unset($item);

        if (! $updated) {
            $menuItems[] = [
                'id' => '2',
                'label' => 'EdGenie এর প্রোগ্রামসমূহ',
                'label_en' => 'EdGenie Programs',
                'url' => '/courses',
                'is_external' => false,
                'highlight' => false,
                'children' => $children,
            ];
        }

        $header['menu_items'] = $menuItems;
        $setting->header_settings = $header;
        $setting->save();
        Cache::forget('website_settings_public');

        $this->info('Updated EdGenie Programs dropdown with ' . count($children) . ' category links:');
        foreach ($children as $c) {
            $this->line('  - ' . $c['label'] . ' => ' . $c['url']);
        }

        return self::SUCCESS;
    }
}
