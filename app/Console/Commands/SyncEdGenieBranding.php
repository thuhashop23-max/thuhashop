<?php

namespace App\Console\Commands;

use App\Models\BackupSetting;
use App\Models\Course;
use App\Models\CourseBundle;
use App\Models\CoursePurchaseSmsSetting;
use App\Models\Page;
use App\Models\WebsiteSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncEdGenieBranding extends Command
{
    protected $signature = 'edgenie:sync-branding
                            {--wp-root=/home/u825551938/domains/thuhashop.com/public_html : Source WordPress root for read-only local asset copy}';

    protected $description = 'Copy thuhashop.com homepage assets locally, sync EdGenie branding across DB settings/pages, and assign real course/bundle thumbnails';

    /** @var array<int, string> */
    private array $homeMediaRelPaths = [
        // Logo
        '2025/11/THUHA-SHOP.png',
        // Hero Banners
        '2026/02/banner3.png',
        '2026/02/banner_1.png',
        '2026/10/WhatsApp-Image-2026-10-10-at-1.51.31-PM.jpeg',
        // 4 Quick Wing Squares
        '2026/04/Untitled-design-1-1024x1024.png',
        '2026/04/Untitled-design-1024x1024.png',
        '2026/04/Untitled-design-2-1024x1024.png',
        '2026/04/Untitled-design-3-1024x1024.png',
        // Program / Course / Bundle Thumbnails
        '2026/12/Untitled28_20261203020636-1024x578.jpg',
        '2026/11/WhatsApp-Image-2026-11-03-at-4.57.13-AM-1024x576.jpeg',
        '2026/08/17a5f8a0-8043-4dbe-a950-b4abe4188f75-1024x573.jpg',
        '2026/10/WhatsApp-Image-2026-10-28-at-1.45.04-PM-1024x576.jpeg',
        '2026/10/WhatsApp-Image-2026-10-29-at-4.03.40-AM-1024x576.jpeg',
        '2026/04/WhatsApp-Image-2026-04-18-at-11.04.34-PM-1024x576.jpeg',
        '2026/11/WhatsApp-Image-2026-11-07-at-20.07.49-1024x576.jpeg',
        '2026/09/WhatsApp-Image-2026-09-23-at-01.50.52-1024x576.jpeg',
        '2026/09/WhatsApp-Image-2026-09-02-at-17.54.40.jpeg',
        '2026/04/WhatsApp-Image-2026-04-12-at-5.19.17-PM-1024x576.jpeg',
        '2026/08/WhatsApp-Image-2026-08-02-at-02.05.58-1024x576.jpeg',
        '2026/07/Untitled-design-5-1024x576.png',
        '2026/07/photo_2026-08-24_04-11-01-1024x576.jpg',
        '2026/07/WhatsApp-Image-2026-06-29-at-17.31.38-1024x576.jpeg',
        '2026/08/WhatsApp-Image-2026-08-24-at-13.06.34-1024x576.jpeg',
        '2026/08/WhatsApp-Image-2026-08-05-at-15.55.47-1024x576.jpeg',
        '2026/08/WhatsApp-Image-2026-08-04-at-18.18.01-1024x576.jpeg',
        '2026/08/WhatsApp-Image-2026-08-24-at-13.06.35-1-1024x576.jpeg',
        '2026/07/WhatsApp-Image-2026-07-17-at-15.06.14-1024x576.jpeg',
        '2026/05/WhatsApp-Image-2026-06-01-at-05.58.09-1-1024x576.jpeg',
        '2026/06/WhatsApp-Image-2026-06-01-at-05.55.38-1024x576.jpeg',
        '2026/06/Cycle-01-Design-in-Edgenie111-1024x576.jpg',
        '2026/06/একাডেমিক-টু-এডমিশন-কোর্স-Edgenie-Thumbnail-1-1024x576.png',
        '2026/06/111222-1024x576.jpeg',
        '2026/06/1122-1024x576.jpeg',
        // 8 DMC Topper Photos
        '2026/01/614948397_1193905102890057_7597575098728067428_n.jpg',
        '2026/01/613537609_1193905152890052_6601593178459891654_n.jpg',
        '2026/01/614532807_1193905099556724_6986124548256865007_n.jpg',
        '2026/01/612615150_1193905189556715_2335872542468934930_n.jpg',
        '2026/01/613150831_1193905162890051_8683833089673600858_n1.jpg',
        '2026/01/612535513_1193905196223381_7589993871173636954_n2.jpg',
        '2026/01/1.jpg',
        '2026/01/2.jpg',
    ];

    /** @var array<string, string> keyword => relative path */
    private array $programThumbnailMap = [
        'EdGenie Pre Medical 2027' => '2026/12/Untitled28_20261203020636-1024x578.jpg',
        'Medical Comeback' => '2026/11/WhatsApp-Image-2026-11-03-at-4.57.13-AM-1024x576.jpeg',
        'Master Solving' => '2026/08/17a5f8a0-8043-4dbe-a950-b4abe4188f75-1024x573.jpg',
        'Medical EndGame' => '2026/10/WhatsApp-Image-2026-10-28-at-1.45.04-PM-1024x576.jpeg',
        'GKE Recovery' => '2026/10/WhatsApp-Image-2026-10-29-at-4.03.40-AM-1024x576.jpeg',
        'Quick Recap' => '2026/04/WhatsApp-Image-2026-04-18-at-11.04.34-PM-1024x576.jpeg',
        'TOP 20000' => '2026/11/WhatsApp-Image-2026-11-07-at-20.07.49-1024x576.jpeg',
        'DU Question Bank' => '2026/09/WhatsApp-Image-2026-09-23-at-01.50.52-1024x576.jpeg',
        'Final Revision Program' => '2026/09/WhatsApp-Image-2026-09-02-at-17.54.40.jpeg',
        '2nd Timer' => '2026/04/WhatsApp-Image-2026-04-12-at-5.19.17-PM-1024x576.jpeg',
        'GKE Full Course' => '2026/08/WhatsApp-Image-2026-08-02-at-02.05.58-1024x576.jpeg',
        'GKE Exam Batch' => '2026/07/Untitled-design-5-1024x576.png',
        'Admission English' => '2026/07/photo_2026-08-24_04-11-01-1024x576.jpg',
        'English Memorizing' => '2026/07/WhatsApp-Image-2026-06-29-at-17.31.38-1024x576.jpeg',
        'English Grammar' => '2026/08/WhatsApp-Image-2026-08-24-at-13.06.34-1024x576.jpeg',
        'Medical Full Course 2026' => '2026/08/WhatsApp-Image-2026-08-04-at-18.18.01-1024x576.jpeg',
        'HSC 26 Medical Full Exam Batch' => '2026/08/WhatsApp-Image-2026-08-24-at-13.06.35-1-1024x576.jpeg',
        'Advanced PreMedical 2027' => '2026/07/WhatsApp-Image-2026-07-17-at-15.06.14-1024x576.jpeg',
        'Advanced pre-medical 27' => '2026/07/WhatsApp-Image-2026-07-17-at-15.06.14-1024x576.jpeg',
        'HSC 28 Mentorship' => '2026/05/WhatsApp-Image-2026-06-01-at-05.58.09-1-1024x576.jpeg',
        'Cycle -1 HSC 28' => '2026/06/WhatsApp-Image-2026-06-01-at-05.55.38-1024x576.jpeg',
        'Cycle -2 HSC 28' => '2026/06/Cycle-01-Design-in-Edgenie111-1024x576.jpg',
        'HSC 28 Academic' => '2026/06/একাডেমিক-টু-এডমিশন-কোর্স-Edgenie-Thumbnail-1-1024x576.png',
        'HSC 28' => '2026/06/111222-1024x576.jpeg',
        'HSC Exam Batch' => '2026/06/1122-1024x576.jpeg',
    ];

    public function handle(): int
    {
        $wpRoot = rtrim((string) $this->option('wp-root'), '/');
        $destRoot = storage_path('app/public/home-media');
        if (! is_dir($destRoot)) {
            @mkdir($destRoot, 0755, true);
        }

        // 1. Copy all homepage assets read-only from local WP uploads
        $copied = 0;
        $reused = 0;
        $missing = 0;

        foreach ($this->homeMediaRelPaths as $rel) {
            $src = $wpRoot . '/wp-content/uploads/' . $rel;
            if (! is_file($src)) {
                // Fallback without resized suffix
                $orig = preg_replace('/-\d+x\d+(?=\.[A-Za-z0-9]+$)/', '', $rel);
                if ($orig && is_file($wpRoot . '/wp-content/uploads/' . $orig)) {
                    $src = $wpRoot . '/wp-content/uploads/' . $orig;
                } else {
                    $missing++;
                    continue;
                }
            }
            $dest = $destRoot . '/' . $rel;
            if (is_file($dest)) {
                $reused++;
                continue;
            }
            $dir = dirname($dest);
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (@copy($src, $dest)) {
                $copied++;
            } else {
                $missing++;
            }
        }

        $this->info("Home media assets: copied={$copied}, reused={$reused}, missing={$missing}");

        // 2. Assign copied thumbnails to matching courses & bundles that currently lack thumbnails
        $coursesUpdated = 0;
        $bundlesUpdated = 0;
        foreach ($this->programThumbnailMap as $keyword => $rel) {
            $publicUrl = '/storage/home-media/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
            if (! is_file($destRoot . '/' . $rel)) {
                continue;
            }
            $coursesUpdated += DB::table('courses')
                ->where(function ($q) {
                    $q->whereNull('thumbnail')->orWhere('thumbnail', '');
                })
                ->where('title', 'like', "%{$keyword}%")
                ->update(['thumbnail' => $publicUrl]);

            $bundlesUpdated += DB::table('course_bundles')
                ->where(function ($q) {
                    $q->whereNull('thumbnail')->orWhere('thumbnail', '');
                })
                ->where('title', 'like', "%{$keyword}%")
                ->update(['thumbnail' => $publicUrl]);
        }
        $this->info("Updated thumbnails: courses={$coursesUpdated}, bundles={$bundlesUpdated}");

        // 3. Update WebsiteSetting to EdGenie + ThuhaShop layout/footer/colors
        $setting = WebsiteSetting::current();
        $logoUrl = is_file($destRoot . '/2025/11/THUHA-SHOP.png')
            ? '/storage/home-media/2025/11/THUHA-SHOP.png'
            : null;

        $header = WebsiteSetting::defaultHeaderSettings();
        $header['logo_url'] = $logoUrl;
        $header['brand_title'] = 'EdGenie';
        $header['brand_subtitle'] = '';
        $header['menu_items'] = [
            ['id' => '1', 'label' => 'হোম', 'label_en' => 'Home', 'url' => '/', 'is_external' => false, 'highlight' => false],
            [
                'id' => '2',
                'label' => 'EdGenie এর প্রোগ্রামসমূহ',
                'label_en' => 'EdGenie Programs',
                'url' => '/courses',
                'is_external' => false,
                'highlight' => false,
                'children' => [
                    ['id' => '2-1', 'label' => "HSC'25 ব্যাচের প্রোগ্রামসমূহ", 'label_en' => "HSC'25 Programs", 'url' => '/?tab=hsc25#programs'],
                    ['id' => '2-2', 'label' => "HSC'26 ব্যাচের প্রোগ্রামসমূহ", 'label_en' => "HSC'26 Programs", 'url' => '/?tab=hsc26#programs'],
                    ['id' => '2-3', 'label' => "HSC'27 ব্যাচের প্রোগ্রামসমূহ", 'label_en' => "HSC'27 Programs", 'url' => '/?tab=hsc27#programs'],
                    ['id' => '2-4', 'label' => "HSC'28 ব্যাচের প্রোগ্রামসমূহ", 'label_en' => "HSC'28 Programs", 'url' => '/?tab=hsc28#programs'],
                ],
            ],
            ['id' => '3', 'label' => 'সকল কোর্স', 'label_en' => 'All Courses', 'url' => '/courses', 'is_external' => false, 'highlight' => false],
            ['id' => '4', 'label' => 'অনলাইন এক্সাম', 'label_en' => 'Online Exams', 'url' => '/student/exams', 'is_external' => false, 'highlight' => true],
        ];

        $footer = WebsiteSetting::defaultFooterSettings();
        $footer['logo_url'] = $logoUrl;

        $setting->update([
            'site_name' => 'EdGenie',
            'site_tagline' => 'Medical, Varsity & HSC Academic Platform',
            'logo_url' => $logoUrl,
            'contact_email' => 'support@thuhashop.com',
            'contact_phone' => '01643211561',
            'primary_color' => '#e81140',
            'secondary_color' => '#0C0E14',
            'copyright_text' => 'স্বত্ব © ২০২৬ EdGenie কর্তৃক সর্বস্বত্ব সংরক্ষিত',
            'header_settings' => $header,
            'footer_settings' => $footer,
        ]);

        // 4. Clean any Monologue strings inside pages, backup_settings, and sms settings
        foreach (Page::all() as $page) {
            if ($page->slug === 'home') {
                // Clear old Monologue seeded builder blocks so our new EdGenie ThuhaShop-style HomePage renders directly
                $page->update([
                    'title' => 'EdGenie Home',
                    'meta_title' => 'EdGenie | Medical, Varsity & HSC Platform',
                    'blocks' => [],
                ]);
                continue;
            }
            $json = json_encode($page->blocks, JSON_UNESCAPED_UNICODE);
            if (is_string($json) && preg_match('/monologue|মনোলগ/i', $json)) {
                $clean = preg_replace('/মনোলগ এডু \(Monologue Edu\)|মনোলগ এডু|Monologue Edu|MonologueEdu|Monologue/iu', 'EdGenie', $json);
                $page->update([
                    'meta_title' => preg_replace('/Monologue Edu|Monologue/i', 'EdGenie', (string) $page->meta_title),
                    'blocks' => json_decode((string) $clean, true),
                ]);
            }
        }

        try {
            DB::table('backup_settings')
                ->where('google_drive_folder_name', 'like', '%Monologue%')
                ->update(['google_drive_folder_name' => 'EdGenie Backups']);
        } catch (\Throwable $e) {}

        try {
            $sms = CoursePurchaseSmsSetting::first();
            if ($sms && str_contains((string) $sms->general_template, 'Monologue')) {
                $sms->update([
                    'general_template' => str_replace(['Monologue Edu', 'Monologue'], 'EdGenie', (string) $sms->general_template),
                ]);
            }
        } catch (\Throwable $e) {}

        $this->info('EdGenie branding synced successfully across WebsiteSettings, Pages, SMS, and BackupSettings!');
        return Command::SUCCESS;
    }
}
