<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Course;
use App\Models\CourseBundle;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;

class MigrateLearnDashContent extends Command
{
    protected $signature = 'migrate:learndash-content
                            {--wp-config= : Path to WordPress wp-config.php (read-only)}
                            {--site-url=https://thuhashop.com : Source WordPress site URL for resolving attachment paths}
                            {--inspect : Read-only inspection of LearnDash courses, groups, lessons, topics, and pricing without importing}
                            {--audit-lectures : Read-only audit of how lectures, videos, and study materials are stored on source and target}
                            {--sync-lectures : Re-sync all LearnDash course sections, lessons, topics, video URLs, and PDF/Drive study materials}
                            {--include-drafts : Also import draft/private courses and groups as draft status}
                            {--sleep-ms=30 : Milliseconds to pause between read queries to protect live site}';

    protected $description = 'Safely migrate LearnDash Pro courses (with lessons/sections) and groups (as bundles) read-only from WordPress into Laravel';

    public function handle(): int
    {
        $conn = $this->parseWpConfig((string) $this->option('wp-config'));
        if (! $conn) {
            return Command::INVALID;
        }

        $prefix = $conn['prefix'];
        if (! preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
            $this->error('Invalid WordPress table prefix.');
            return Command::FAILURE;
        }

        try {
            $dsn = "mysql:host={$conn['host']};port={$conn['port']};dbname={$conn['database']};charset=utf8mb4";
            $pdo = new PDO($dsn, $conn['username'], $conn['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            // Strictly read-only session on source WordPress DB — zero writes, zero locks
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        } catch (\Throwable $e) {
            $this->error('Database connection failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $postsT = "`{$prefix}posts`";
        $metaT = "`{$prefix}postmeta`";
        $termsT = "`{$prefix}terms`";
        $taxT = "`{$prefix}term_taxonomy`";
        $relT = "`{$prefix}term_relationships`";

        // 1. Fetch counts by post_type and post_status
        $countRows = $pdo->query(
            "SELECT post_type, post_status, COUNT(*) AS cnt
             FROM {$postsT}
             WHERE post_type IN ('sfwd-courses', 'groups', 'sfwd-lessons', 'sfwd-topic', 'product')
               AND post_status IN ('publish', 'draft', 'private', 'pending')
             GROUP BY post_type, post_status
             ORDER BY post_type, post_status"
        )->fetchAll();

        $this->info("Connected read-only to [{$conn['database']}] (prefix: {$prefix}).");
        foreach ($countRows as $r) {
            $this->line(" - {$r['post_type']} [{$r['post_status']}]: {$r['cnt']}");
        }

        $statuses = $this->option('include-drafts')
            ? "'publish','draft','private','pending'"
            : "'publish'";

        $wpCourses = $pdo->query(
            "SELECT ID, post_title, post_name, post_content, post_excerpt, post_status, menu_order, post_date
             FROM {$postsT}
             WHERE post_type = 'sfwd-courses' AND post_status IN ({$statuses})
             ORDER BY menu_order ASC, ID ASC"
        )->fetchAll();

        $wpGroups = $pdo->query(
            "SELECT ID, post_title, post_name, post_content, post_excerpt, post_status, menu_order, post_date
             FROM {$postsT}
             WHERE post_type = 'groups' AND post_status IN ({$statuses})
             ORDER BY menu_order ASC, ID ASC"
        )->fetchAll();

        // Map LearnDash Group -> Course IDs via learndash_group_enrolled_{group_id} on courses
        $groupCourseMap = $this->fetchGroupCourseMap($pdo, $metaT, $wpCourses, $wpGroups);

        // Fetch WooCommerce product prices linked to LearnDash courses/groups (if WooCommerce + LearnDash integration is used)
        $wooPriceMap = $this->fetchWooCommerceLinkedPrices($pdo, $postsT, $metaT);

        if ($this->option('audit-lectures')) {
            return $this->auditLectures($pdo, $postsT, $metaT);
        }

        if ($this->option('inspect')) {
            $this->newLine();
            $this->info('LearnDash Courses (' . count($wpCourses) . '):');
            foreach (array_slice($wpCourses, 0, 50) as $c) {
                $cid = (int) $c['ID'];
                $ldMeta = $this->fetchSinglePostMeta($pdo, $metaT, $cid, ['_sfwd-courses', '_thumbnail_id', 'course_sections', 'ld_course_steps']);
                $priceInfo = $this->extractCoursePrice($ldMeta, $wooPriceMap['course'][$cid] ?? null);
                $this->line("  [Course #{$cid}] ({$c['post_status']}) {$c['post_title']} | price={$priceInfo['price']}, sale={$priceInfo['sale_price']}");
            }

            $this->newLine();
            $this->info('LearnDash Groups (' . count($wpGroups) . '):');
            foreach (array_slice($wpGroups, 0, 50) as $g) {
                $gid = (int) $g['ID'];
                $gMeta = $this->fetchSinglePostMeta($pdo, $metaT, $gid, ['_groups', '_thumbnail_id']);
                $priceInfo = $this->extractGroupPrice($gMeta, $wooPriceMap['group'][$gid] ?? null);
                $linkedCids = $groupCourseMap[$gid] ?? [];
                $this->line("  [Group #{$gid}] ({$g['post_status']}) {$g['post_title']} | courses=" . count($linkedCids) . " [" . implode(',', $linkedCids) . "] | price={$priceInfo['price']}, sale={$priceInfo['sale_price']}");
            }

            $this->newLine();
            $this->info('WooCommerce linked items: courses=' . count($wooPriceMap['course']) . ', groups=' . count($wooPriceMap['group']));
            return Command::SUCCESS;
        }

        // --- IMPORT MODE ---
        $siteUrl = rtrim((string) $this->option('site-url'), '/');
        $sleepUs = max(0, (int) $this->option('sleep-ms')) * 1000;
        $defaultInstructorId = User::where('role', User::ROLE_ADMIN)->value('id')
            ?? User::where('role', User::ROLE_TEACHER)->value('id')
            ?? User::value('id');

        // Preload LearnDash course categories
        $wpCourseCategories = $this->fetchCourseCategories($pdo, $termsT, $taxT, $relT, $wpCourses);

        // Step 1: Import Courses (+ Sections + Lessons/Topics)
        $wpToLaravelCourseId = [];
        $coursesCreated = 0;
        $coursesUpdated = 0;
        $sectionsImported = 0;
        $lessonsImported = 0;
        $attachmentsImported = 0;

        foreach ($wpCourses as $c) {
            $wpCourseId = (int) $c['ID'];
            $meta = $this->fetchSinglePostMeta($pdo, $metaT, $wpCourseId, [
                '_sfwd-courses',
                '_thumbnail_id',
                'course_sections',
                'ld_course_steps',
            ]);

            $title = html_entity_decode(trim((string) $c['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($title === '') {
                $title = "Course #{$wpCourseId}";
            }

            $slug = $this->buildUniqueCourseSlug((string) $c['post_name'], $title, $wpCourseId);
            $thumbnail = $this->resolveThumbnailUrl($pdo, $postsT, $metaT, $meta['_thumbnail_id'] ?? null, $siteUrl);
            $priceInfo = $this->extractCoursePrice($meta, $wooPriceMap['course'][$wpCourseId] ?? null);

            $description = trim((string) $c['post_content']);
            $shortDesc = trim(strip_tags((string) $c['post_excerpt']));
            if ($shortDesc === '' && $description !== '') {
                $shortDesc = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($description)) ?? ''), 280);
            }

            $status = $c['post_status'] === 'publish' ? Course::STATUS_PUBLISHED : Course::STATUS_DRAFT;

            // Match existing migrated course by slug or exact title
            $existing = Course::withTrashed()
                ->where('slug', $slug)
                ->orWhere('title', $title)
                ->first();

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->update([
                    'title' => $title,
                    'short_description' => $shortDesc ?: $existing->short_description,
                    'description' => $description ?: $existing->description,
                    'thumbnail' => $thumbnail ?: $existing->thumbnail,
                    'price' => $priceInfo['price'],
                    'sale_price' => $priceInfo['sale_price'],
                    'status' => $status,
                ]);
                $course = $existing;
                $coursesUpdated++;
            } else {
                $course = Course::create([
                    'instructor_id' => $defaultInstructorId,
                    'title' => $title,
                    'slug' => $slug,
                    'short_description' => $shortDesc,
                    'description' => $description,
                    'thumbnail' => $thumbnail,
                    'price' => $priceInfo['price'],
                    'sale_price' => $priceInfo['sale_price'],
                    'is_featured' => false,
                    'enable_manual_payment' => true,
                    'enable_sslcommerz' => true,
                    'status' => $status,
                ]);
                if ($defaultInstructorId) {
                    $course->instructors()->syncWithoutDetaching([$defaultInstructorId => ['is_primary' => true]]);
                }
                $coursesCreated++;
            }

            $wpToLaravelCourseId[$wpCourseId] = $course->id;

            // Sync LearnDash course categories
            if (! empty($wpCourseCategories[$wpCourseId])) {
                $catIds = [];
                foreach ($wpCourseCategories[$wpCourseId] as $wpCat) {
                    $catSlug = Str::slug($wpCat['slug'] ?: $wpCat['name']) ?: ('cat-' . $wpCat['term_id']);
                    $cat = Category::firstOrCreate(
                        ['slug' => $catSlug],
                        ['name' => html_entity_decode($wpCat['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'description' => '']
                    );
                    $catIds[] = $cat->id;
                }
                if (! empty($catIds)) {
                    $course->categories()->syncWithoutDetaching($catIds);
                }
            }

            // Import/sync course sections, lessons/topics, videos, and study material attachments
            if ($this->option('sync-lectures') || $course->lessons()->count() === 0) {
                if ($this->option('sync-lectures')) {
                    $oldLessonIds = $course->lessons()->pluck('id')->all();
                    if (! empty($oldLessonIds)) {
                        LessonAttachment::whereIn('lesson_id', $oldLessonIds)->delete();
                    }
                    $course->lessons()->delete();
                    $course->ownedSections()->delete();
                }
                [$secCount, $lesCount, $attCount] = $this->importCourseCurriculum($pdo, $postsT, $metaT, $wpCourseId, $meta, $course);
                $sectionsImported += $secCount;
                $lessonsImported += $lesCount;
                $attachmentsImported += $attCount;
            }

            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
        }

        // Step 2: Import LearnDash Groups as Laravel CourseBundles
        $bundlesCreated = 0;
        $bundlesUpdated = 0;
        $totalBundleCourseLinks = 0;

        foreach ($wpGroups as $g) {
            $wpGroupId = (int) $g['ID'];
            $gMeta = $this->fetchSinglePostMeta($pdo, $metaT, $wpGroupId, ['_groups', '_thumbnail_id']);

            $title = html_entity_decode(trim((string) $g['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($title === '') {
                $title = "Bundle #{$wpGroupId}";
            }

            $slug = $this->buildUniqueBundleSlug((string) $g['post_name'], $title, $wpGroupId);
            $thumbnail = $this->resolveThumbnailUrl($pdo, $postsT, $metaT, $gMeta['_thumbnail_id'] ?? null, $siteUrl);
            $priceInfo = $this->extractGroupPrice($gMeta, $wooPriceMap['group'][$wpGroupId] ?? null);

            $description = trim((string) $g['post_content']);
            $shortDesc = trim(strip_tags((string) $g['post_excerpt']));
            if ($shortDesc === '' && $description !== '') {
                $shortDesc = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($description)) ?? ''), 280);
            }

            $status = $g['post_status'] === 'publish' ? 'published' : 'draft';

            // Resolve linked Laravel course IDs
            $linkedWpCourseIds = $groupCourseMap[$wpGroupId] ?? [];
            $laravelCourseIds = [];
            foreach ($linkedWpCourseIds as $lcid) {
                if (isset($wpToLaravelCourseId[$lcid])) {
                    $laravelCourseIds[] = $wpToLaravelCourseId[$lcid];
                }
            }

            // Calculate fallback regular_price from sum of linked courses if LearnDash/Woo price is 0
            $regularPrice = $priceInfo['price'];
            $salePrice = $priceInfo['sale_price'] ?? $regularPrice;
            if ($regularPrice <= 0 && ! empty($laravelCourseIds)) {
                $sumCourses = (float) Course::whereIn('id', $laravelCourseIds)->sum('price');
                if ($sumCourses > 0) {
                    $regularPrice = $sumCourses;
                    if ($salePrice <= 0) {
                        $salePrice = $sumCourses;
                    }
                }
            }

            $existingBundle = CourseBundle::withTrashed()
                ->where('slug', $slug)
                ->orWhere('title', $title)
                ->first();

            if ($existingBundle) {
                if ($existingBundle->trashed()) {
                    $existingBundle->restore();
                }
                $existingBundle->update([
                    'title' => $title,
                    'thumbnail' => $thumbnail ?: $existingBundle->thumbnail,
                    'short_description' => $shortDesc ?: $existingBundle->short_description,
                    'description' => $description ?: $existingBundle->description,
                    'regular_price' => $regularPrice,
                    'sale_price' => $salePrice,
                    'status' => $status,
                ]);
                $bundle = $existingBundle;
                $bundlesUpdated++;
            } else {
                $bundle = CourseBundle::create([
                    'title' => $title,
                    'slug' => $slug,
                    'thumbnail' => $thumbnail,
                    'short_description' => $shortDesc,
                    'description' => $description,
                    'regular_price' => $regularPrice,
                    'sale_price' => $salePrice,
                    'status' => $status,
                ]);
                $bundlesCreated++;
            }

            if (! empty($laravelCourseIds)) {
                $syncData = [];
                foreach (array_values(array_unique($laravelCourseIds)) as $idx => $cid) {
                    $syncData[$cid] = ['sort_order' => $idx + 1];
                }
                $bundle->courses()->sync($syncData);
                $totalBundleCourseLinks += count($syncData);
            }

            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
        }

        $this->newLine();
        $this->info('LearnDash migration completed safely (read-only on source)!');
        $this->line("Courses created: {$coursesCreated}, updated: {$coursesUpdated}");
        $this->line("Sections imported: {$sectionsImported}, lessons/topics imported: {$lessonsImported}, study materials/PDFs attached: {$attachmentsImported}");
        $this->line("Bundles (from LearnDash Groups) created: {$bundlesCreated}, updated: {$bundlesUpdated}");
        $this->line("Total bundle-to-course links synced: {$totalBundleCourseLinks}");
        $this->line('Total courses now in main.thuhashop.com: ' . Course::count());
        $this->line('Total lessons now in main.thuhashop.com: ' . Lesson::count() . ' (with video: ' . Lesson::whereNotNull('video_url')->where('video_url', '!=', '')->count() . ')');
        $this->line('Total study material attachments now in main.thuhashop.com: ' . LessonAttachment::count());
        $this->line('Total bundles now in main.thuhashop.com: ' . CourseBundle::count());

        return Command::SUCCESS;
    }

    protected function auditLectures(PDO $pdo, string $postsT, string $metaT): int
    {
        $totalCourses = Course::count();
        $coursesWithLessons = Course::has('lessons')->count();
        $totalLessons = Lesson::count();
        $lessonsWithVideo = Lesson::whereNotNull('video_url')->where('video_url', '!=', '')->count();
        $lessonsWithContent = Lesson::whereNotNull('content')->where('content', '!=', '')->count();

        $this->info("=== TARGET (main.thuhashop.com) ===");
        $this->line("Courses: {$totalCourses} (with lessons: {$coursesWithLessons}, with 0 lessons: " . ($totalCourses - $coursesWithLessons) . ")");
        $this->line("Lessons: {$totalLessons} | with video_url: {$lessonsWithVideo} | with content: {$lessonsWithContent}");

        // Sample courses with 0 lessons
        $emptyCourses = Course::doesntHave('lessons')->select('id', 'title')->limit(15)->get();
        $this->line('Sample courses with 0 lessons:');
        foreach ($emptyCourses as $ec) {
            $this->line(" - [{$ec->id}] {$ec->title}");
        }

        $this->newLine();
        $this->info("=== SOURCE (thuhashop.com, read-only) ===");

        // Check video/player post types
        $ptRows = $pdo->query(
            "SELECT post_type, COUNT(*) AS cnt FROM {$postsT}
             WHERE post_status = 'publish' AND (post_type LIKE '%video%' OR post_type LIKE '%presto%' OR post_type LIKE '%sfwd%' OR post_type LIKE '%ld%' OR post_type LIKE '%lesson%' OR post_type LIKE '%topic%')
             GROUP BY post_type ORDER BY cnt DESC"
        )->fetchAll();
        $this->line('Relevant WP post_types:');
        foreach ($ptRows as $r) {
            $this->line(" - {$r['post_type']}: {$r['cnt']}");
        }

        // Check meta_keys on sample 50 sfwd-lessons and 50 sfwd-topic
        foreach (['sfwd-lessons', 'sfwd-topic'] as $pt) {
            $sampleIds = $pdo->query("SELECT ID FROM {$postsT} WHERE post_type = '{$pt}' AND post_status = 'publish' ORDER BY ID DESC LIMIT 50")->fetchAll(PDO::FETCH_COLUMN);
            if (! empty($sampleIds)) {
                $in = implode(',', array_map('intval', $sampleIds));
                $mkRows = $pdo->query("SELECT meta_key, COUNT(*) AS cnt FROM {$metaT} WHERE post_id IN ({$in}) GROUP BY meta_key ORDER BY cnt DESC LIMIT 20")->fetchAll();
                $this->line("Top meta_keys on latest 50 {$pt}:");
                foreach ($mkRows as $mk) {
                    $this->line(" - {$mk['meta_key']}: {$mk['cnt']}");
                }

                // Sample 5 actual items (title, content snippet, video meta, materials meta)
                $samples = $pdo->query("SELECT ID, post_title, LEFT(post_content, 400) AS snippet FROM {$postsT} WHERE post_type = '{$pt}' AND post_status = 'publish' AND post_content != '' ORDER BY ID DESC LIMIT 5")->fetchAll();
                $this->line("Sample {$pt} with non-empty post_content:");
                foreach ($samples as $s) {
                    $clean = preg_replace('/\s+/', ' ', (string) $s['snippet']);
                    $this->line(" [ID {$s['ID']}] {$s['post_title']} => {$clean}");
                }

                // Check _sfwd-lessons / _sfwd-topic keys populated
                $sfwdKey = "_{$pt}";
                $sfwdSamples = $pdo->query("SELECT post_id, meta_value FROM {$metaT} WHERE post_id IN ({$in}) AND meta_key = '{$sfwdKey}' LIMIT 10")->fetchAll();
                $nonEmptyFields = [];
                foreach ($sfwdSamples as $ss) {
                    $arr = $this->safeUnserialize((string) $ss['meta_value']);
                    if (is_array($arr)) {
                        foreach ($arr as $k => $v) {
                            if ($v !== '' && $v !== null && $v !== [] && $v !== '0' && $v !== 0) {
                                $preview = is_scalar($v) ? mb_substr((string) $v, 0, 80) : gettype($v);
                                $nonEmptyFields[$k] = $preview;
                            }
                        }
                    }
                }
                $this->line("Sample non-empty {$sfwdKey} fields:");
                foreach ($nonEmptyFields as $k => $v) {
                    $this->line(" - {$k} = {$v}");
                }
            }
        }

        // Check how many sfwd-courses have ld_course_steps vs only course_id meta on lessons
        $coursesWithSteps = (int) $pdo->query(
            "SELECT COUNT(DISTINCT pm.post_id) FROM {$metaT} pm
             INNER JOIN {$postsT} p ON p.ID = pm.post_id
             WHERE p.post_type = 'sfwd-courses' AND p.post_status = 'publish'
               AND pm.meta_key = 'ld_course_steps' AND pm.meta_value != ''"
        )->fetchColumn();
        $this->line("Published courses with ld_course_steps meta: {$coursesWithSteps}");

        return Command::SUCCESS;
    }

    /**
     * @param array<int, array<string, mixed>> $wpCourses
     * @param array<int, array<string, mixed>> $wpGroups
     * @return array<int, array<int, int>>
     */
    protected function fetchGroupCourseMap(PDO $pdo, string $metaT, array $wpCourses, array $wpGroups): array
    {
        $map = [];
        $validCourseIds = [];
        foreach ($wpCourses as $c) {
            $validCourseIds[(int) $c['ID']] = true;
        }
        foreach ($wpGroups as $g) {
            $map[(int) $g['ID']] = [];
        }

        if (empty($validCourseIds) || empty($map)) {
            return $map;
        }

        // Standard LearnDash Pro mapping: post_id = course_id, meta_key = 'learndash_group_enrolled_{group_id}'
        $courseIdList = implode(',', array_keys($validCourseIds));
        $rows = $pdo->query(
            "SELECT post_id, meta_key
             FROM {$metaT}
             WHERE post_id IN ({$courseIdList})
               AND meta_key LIKE 'learndash_group_enrolled_%'"
        )->fetchAll();

        foreach ($rows as $row) {
            if (preg_match('/^learndash_group_enrolled_(\d+)$/', (string) $row['meta_key'], $m)) {
                $gid = (int) $m[1];
                $cid = (int) $row['post_id'];
                if (isset($map[$gid]) && ! in_array($cid, $map[$gid], true)) {
                    $map[$gid][] = $cid;
                }
            }
        }

        return $map;
    }

    /**
     * Detect WooCommerce products linked to LearnDash courses (_related_course) or groups (_related_group).
     *
     * @return array{course: array<int, array{price:float,sale_price:?float}>, group: array<int, array{price:float,sale_price:?float}>}
     */
    protected function fetchWooCommerceLinkedPrices(PDO $pdo, string $postsT, string $metaT): array
    {
        $result = ['course' => [], 'group' => []];

        $productMetaRows = $pdo->query(
            "SELECT pm.post_id, pm.meta_key, pm.meta_value
             FROM {$metaT} pm
             INNER JOIN {$postsT} p ON p.ID = pm.post_id
             WHERE p.post_type = 'product'
               AND p.post_status IN ('publish', 'private', 'draft')
               AND pm.meta_key IN ('_related_course', '_related_group', '_regular_price', '_sale_price', '_price')"
        )->fetchAll();

        $byProduct = [];
        foreach ($productMetaRows as $r) {
            $byProduct[(int) $r['post_id']][$r['meta_key']] = $r['meta_value'];
        }

        foreach ($byProduct as $pm) {
            $regular = is_numeric($pm['_regular_price'] ?? null) ? (float) $pm['_regular_price'] : 0.0;
            $sale = is_numeric($pm['_sale_price'] ?? null) && (float) $pm['_sale_price'] >= 0 && ($pm['_sale_price'] ?? '') !== ''
                ? (float) $pm['_sale_price']
                : null;
            $effective = is_numeric($pm['_price'] ?? null) ? (float) $pm['_price'] : 0.0;
            if ($regular <= 0 && $effective > 0) {
                $regular = $effective;
            }

            if (! empty($pm['_related_course'])) {
                $related = $this->safeUnserialize($pm['_related_course']);
                if (is_array($related) && count($related) === 1) {
                    $cid = (int) reset($related);
                    if ($cid > 0 && ! isset($result['course'][$cid])) {
                        $result['course'][$cid] = ['price' => $regular, 'sale_price' => $sale];
                    }
                }
            }

            if (! empty($pm['_related_group'])) {
                $related = $this->safeUnserialize($pm['_related_group']);
                if (is_array($related)) {
                    foreach ($related as $gidRaw) {
                        $gid = (int) $gidRaw;
                        if ($gid > 0 && ! isset($result['group'][$gid])) {
                            $result['group'][$gid] = ['price' => $regular, 'sale_price' => $sale];
                        }
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $wpCourses
     * @return array<int, array<int, array{term_id:int,name:string,slug:string}>>
     */
    protected function fetchCourseCategories(PDO $pdo, string $termsT, string $taxT, string $relT, array $wpCourses): array
    {
        if (empty($wpCourses)) {
            return [];
        }
        $ids = implode(',', array_map(static fn ($c) => (int) $c['ID'], $wpCourses));
        $rows = $pdo->query(
            "SELECT tr.object_id, t.term_id, t.name, t.slug
             FROM {$relT} tr
             INNER JOIN {$taxT} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             INNER JOIN {$termsT} t ON t.term_id = tt.term_id
             WHERE tr.object_id IN ({$ids})
               AND tt.taxonomy IN ('ld_course_category', 'category')"
        )->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['object_id']][] = [
                'term_id' => (int) $r['term_id'],
                'name' => (string) $r['name'],
                'slug' => (string) $r['slug'],
            ];
        }
        return $out;
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, string>
     */
    protected function fetchSinglePostMeta(PDO $pdo, string $metaT, int $postId, array $keys): array
    {
        $ph = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $pdo->prepare("SELECT meta_key, meta_value FROM {$metaT} WHERE post_id = ? AND meta_key IN ({$ph})");
        $stmt->execute(array_merge([$postId], $keys));
        $out = [];
        while ($row = $stmt->fetch()) {
            if (! isset($out[$row['meta_key']])) {
                $out[$row['meta_key']] = (string) $row['meta_value'];
            }
        }
        return $out;
    }

    /**
     * @param array<string, string> $meta
     * @return array{0:int,1:int,2:int} [sectionsCount, lessonsCount, attachmentsCount]
     */
    protected function importCourseCurriculum(PDO $pdo, string $postsT, string $metaT, int $wpCourseId, array $meta, Course $course): array
    {
        // Parse ordered lesson/topic IDs from ld_course_steps if present
        $orderedLessonIds = [];
        $topicsByLesson = [];

        if (! empty($meta['ld_course_steps'])) {
            $steps = $this->safeUnserialize($meta['ld_course_steps']);
            if (is_array($steps)) {
                $hLessons = $steps['steps']['h']['sfwd-lessons'] ?? $steps['h']['sfwd-lessons'] ?? null;
                if (is_array($hLessons)) {
                    foreach ($hLessons as $lid => $lData) {
                        $lidInt = (int) $lid;
                        if ($lidInt > 0) {
                            $orderedLessonIds[] = $lidInt;
                            $topicsByLesson[$lidInt] = [];
                            if (is_array($lData) && ! empty($lData['sfwd-topic']) && is_array($lData['sfwd-topic'])) {
                                foreach (array_keys($lData['sfwd-topic']) as $tid) {
                                    if ((int) $tid > 0) {
                                        $topicsByLesson[$lidInt][] = (int) $tid;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        // Also check lessons attached via course_id or ld_course_{id} postmeta (catches any lessons not in ld_course_steps)
        $stmt = $pdo->prepare(
            "SELECT DISTINCT p.ID
             FROM {$postsT} p
             INNER JOIN {$metaT} pm ON pm.post_id = p.ID
             WHERE p.post_type = 'sfwd-lessons'
               AND p.post_status = 'publish'
               AND ((pm.meta_key = 'course_id' AND pm.meta_value = ?) OR pm.meta_key = ?)
             ORDER BY p.menu_order ASC, p.ID ASC"
        );
        $stmt->execute([(string) $wpCourseId, "ld_course_{$wpCourseId}"]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $extraLid) {
            $lidInt = (int) $extraLid;
            if ($lidInt > 0 && ! in_array($lidInt, $orderedLessonIds, true)) {
                $orderedLessonIds[] = $lidInt;
                $topicsByLesson[$lidInt] = [];
            }
        }

        if (empty($orderedLessonIds)) {
            return [0, 0, 0];
        }

        // Also check any topics attached directly via lesson_id meta for lessons that had empty topicsByLesson
        $lessonIdCsv = implode(',', $orderedLessonIds);
        $extraTopicRows = $pdo->query(
            "SELECT p.ID, pm.meta_value AS lesson_id
             FROM {$postsT} p
             INNER JOIN {$metaT} pm ON pm.post_id = p.ID
             WHERE p.post_type = 'sfwd-topic'
               AND p.post_status = 'publish'
               AND pm.meta_key = 'lesson_id'
               AND pm.meta_value IN ({$lessonIdCsv})
             ORDER BY p.menu_order ASC, p.ID ASC"
        )->fetchAll();
        foreach ($extraTopicRows as $etr) {
            $lidInt = (int) $etr['lesson_id'];
            $tidInt = (int) $etr['ID'];
            if (isset($topicsByLesson[$lidInt]) && ! in_array($tidInt, $topicsByLesson[$lidInt], true)) {
                $topicsByLesson[$lidInt][] = $tidInt;
            }
        }

        // Parse LearnDash section headings (course_sections JSON)
        $sectionHeadingsByOrder = [];
        if (! empty($meta['course_sections'])) {
            $decoded = json_decode($meta['course_sections'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $sec) {
                    if (is_array($sec) && isset($sec['order'], $sec['post_title'])) {
                        $sectionHeadingsByOrder[(int) $sec['order']] = html_entity_decode(trim((string) $sec['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                }
            }
        }

        // Fetch all lesson + topic posts in one indexed query
        $allItemIds = $orderedLessonIds;
        foreach ($topicsByLesson as $tids) {
            foreach ($tids as $tid) {
                $allItemIds[] = $tid;
            }
        }
        $allItemIds = array_values(array_unique($allItemIds));
        $idCsv = implode(',', $allItemIds);

        $itemRows = $pdo->query(
            "SELECT ID, post_type, post_title, post_name, post_content, post_status
             FROM {$postsT}
             WHERE ID IN ({$idCsv})"
        )->fetchAll();
        $itemsById = [];
        foreach ($itemRows as $ir) {
            $itemsById[(int) $ir['ID']] = $ir;
        }

        // Fetch LearnDash & Elementor metadata for lessons/topics
        $itemMetaRows = $pdo->query(
            "SELECT post_id, meta_key, meta_value
             FROM {$metaT}
             WHERE post_id IN ({$idCsv})
               AND meta_key IN ('_sfwd-lessons', '_sfwd-topic', '_elementor_data')"
        )->fetchAll();
        $itemMetaById = [];
        foreach ($itemMetaRows as $imr) {
            $itemMetaById[(int) $imr['post_id']][$imr['meta_key']] = (string) $imr['meta_value'];
        }

        $sectionsCreated = 0;
        $lessonsCreated = 0;
        $attachmentsCreated = 0;
        $sectionSort = 0;
        $currentSection = null;
        $lessonSortInSection = 0;

        $hasTopics = false;
        foreach ($topicsByLesson as $tids) {
            if (! empty($tids)) {
                $hasTopics = true;
                break;
            }
        }

        if ($hasTopics) {
            foreach ($orderedLessonIds as $lid) {
                $lPost = $itemsById[$lid] ?? null;
                if (! $lPost || $lPost['post_status'] !== 'publish') {
                    continue;
                }
                $lTitle = html_entity_decode(trim((string) $lPost['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?: "Section #{$lid}";
                $lMeta = $itemMetaById[$lid] ?? [];
                $lVideo = $this->extractVideoUrl($lMeta['_sfwd-lessons'] ?? '', (string) $lPost['post_content'], 'sfwd-lessons_lesson_video_url', $lMeta['_elementor_data'] ?? '');
                $lMaterials = $this->extractStudyMaterials($lMeta['_sfwd-lessons'] ?? '', (string) $lPost['post_content'], 'sfwd-lessons_lesson_materials', $lMeta['_elementor_data'] ?? '', $lVideo);
                $lNotes = $this->cleanLessonNotes((string) $lPost['post_content'], $lVideo, $lMaterials);

                $sectionSort++;
                $section = CourseSection::create([
                    'course_id' => $course->id,
                    'title' => mb_substr($lTitle, 0, 250),
                    'description' => $lNotes ? Str::limit($lNotes, 280) : null,
                    'sort_order' => $sectionSort,
                ]);
                $sectionsCreated++;

                $topicIds = $topicsByLesson[$lid] ?? [];
                $tSort = 0;

                // If the parent LearnDash Lesson has NO sub-topics, OR has its own video/PDF material, add it as the first lecture in this section!
                if (empty($topicIds) || $lVideo !== null || ! empty($lMaterials)) {
                    $tSort++;
                    $attachmentsCreated += $this->createLessonWithMaterials(
                        $course,
                        $section,
                        $lTitle,
                        Str::slug($lPost['post_name'] ?: $lTitle) ?: "lesson-{$lid}",
                        $lNotes,
                        $lVideo,
                        $lMaterials,
                        $tSort
                    );
                    $lessonsCreated++;
                }

                foreach ($topicIds as $tid) {
                    $tPost = $itemsById[$tid] ?? null;
                    if (! $tPost || $tPost['post_status'] !== 'publish') {
                        continue;
                    }
                    $tSort++;
                    $tTitle = html_entity_decode(trim((string) $tPost['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?: "Lesson #{$tid}";
                    $tMeta = $itemMetaById[$tid] ?? [];
                    $tVideo = $this->extractVideoUrl($tMeta['_sfwd-topic'] ?? '', (string) $tPost['post_content'], 'sfwd-topic_lesson_video_url', $tMeta['_elementor_data'] ?? '');
                    $tMaterials = $this->extractStudyMaterials($tMeta['_sfwd-topic'] ?? '', (string) $tPost['post_content'], 'sfwd-topic_topic_materials', $tMeta['_elementor_data'] ?? '', $tVideo);
                    $tNotes = $this->cleanLessonNotes((string) $tPost['post_content'], $tVideo, $tMaterials);

                    $attachmentsCreated += $this->createLessonWithMaterials(
                        $course,
                        $section,
                        $tTitle,
                        Str::slug($tPost['post_name'] ?: $tTitle) ?: "topic-{$tid}",
                        $tNotes,
                        $tVideo,
                        $tMaterials,
                        $tSort
                    );
                    $lessonsCreated++;
                }
            }
        } else {
            // Flat lessons with optional LearnDash section headings
            foreach ($orderedLessonIds as $idx => $lid) {
                if (isset($sectionHeadingsByOrder[$idx])) {
                    $sectionSort++;
                    $currentSection = CourseSection::create([
                        'course_id' => $course->id,
                        'title' => mb_substr($sectionHeadingsByOrder[$idx], 0, 250),
                        'description' => null,
                        'sort_order' => $sectionSort,
                    ]);
                    $sectionsCreated++;
                    $lessonSortInSection = 0;
                }

                $lPost = $itemsById[$lid] ?? null;
                if (! $lPost || $lPost['post_status'] !== 'publish') {
                    continue;
                }

                if (! $currentSection) {
                    $sectionSort++;
                    $currentSection = CourseSection::create([
                        'course_id' => $course->id,
                        'title' => 'কোর্স লেকচারসমূহ',
                        'description' => null,
                        'sort_order' => $sectionSort,
                    ]);
                    $sectionsCreated++;
                    $lessonSortInSection = 0;
                }

                $lessonSortInSection++;
                $lTitle = html_entity_decode(trim((string) $lPost['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?: "Lesson #{$lid}";
                $lMeta = $itemMetaById[$lid] ?? [];
                $lVideo = $this->extractVideoUrl($lMeta['_sfwd-lessons'] ?? '', (string) $lPost['post_content'], 'sfwd-lessons_lesson_video_url', $lMeta['_elementor_data'] ?? '');
                $lMaterials = $this->extractStudyMaterials($lMeta['_sfwd-lessons'] ?? '', (string) $lPost['post_content'], 'sfwd-lessons_lesson_materials', $lMeta['_elementor_data'] ?? '', $lVideo);
                $lNotes = $this->cleanLessonNotes((string) $lPost['post_content'], $lVideo, $lMaterials);

                $attachmentsCreated += $this->createLessonWithMaterials(
                    $course,
                    $currentSection,
                    $lTitle,
                    Str::slug($lPost['post_name'] ?: $lTitle) ?: "lesson-{$lid}",
                    $lNotes,
                    $lVideo,
                    $lMaterials,
                    $lessonSortInSection
                );
                $lessonsCreated++;
            }
        }

        return [$sectionsCreated, $lessonsCreated, $attachmentsCreated];
    }

    /**
     * @param array<int, array{title:string,url:string,type:string}> $materials
     */
    protected function createLessonWithMaterials(
        Course $course,
        CourseSection $section,
        string $title,
        string $slug,
        string $notes,
        ?string $videoUrl,
        array $materials,
        int $sortOrder
    ): int {
        $lesson = Lesson::create([
            'course_id' => $course->id,
            'section_id' => $section->id,
            'title' => mb_substr($title, 0, 250),
            'slug' => mb_substr($slug, 0, 240),
            'content' => $notes !== '' ? $notes : null,
            'video_url' => $videoUrl,
            'duration_minutes' => 0,
            'is_preview' => false,
            'status' => 'published',
            'sort_order' => $sortOrder,
        ]);

        $count = 0;
        foreach ($materials as $mat) {
            LessonAttachment::create([
                'lesson_id' => $lesson->id,
                'file_name' => mb_substr($mat['title'], 0, 250),
                'file_type' => $mat['type'],
                'file_size' => 0,
                'file_path' => mb_substr($mat['url'], 0, 2000),
                'is_private' => false,
            ]);
            $count++;
        }

        return $count;
    }

    protected function extractVideoUrl(string $serializedMeta, string $postContent, string $metaField, string $elementorData = ''): ?string
    {
        if ($serializedMeta !== '') {
            $arr = $this->safeUnserialize($serializedMeta);
            if (is_array($arr) && ! empty($arr[$metaField]) && is_string($arr[$metaField])) {
                $normalized = $this->normalizeVideoUrl($arr[$metaField]);
                if ($normalized) {
                    return $normalized;
                }
            }
        }

        $sources = [$postContent];
        if ($elementorData !== '') {
            $sources[] = str_replace('\/', '/', $elementorData);
        }

        $videoPattern = '/https?:\/\/(?:www\.|m\.)?(?:youtube\.com\/(?:watch\?[^\s"\'<>]*v=[A-Za-z0-9_-]{11}[^\s"\'<>]*|embed\/[A-Za-z0-9_-]{11}[^\s"\'<>]*|live\/[A-Za-z0-9_-]{11}[^\s"\'<>]*|shorts\/[A-Za-z0-9_-]{11}[^\s"\'<>]*)|youtube-nocookie\.com\/embed\/[A-Za-z0-9_-]{11}[^\s"\'<>]*|youtu\.be\/[A-Za-z0-9_-]{11}[^\s"\'<>]*|player\.vimeo\.com\/video\/\d+[^\s"\'<>]*|vimeo\.com\/\d+[^\s"\'<>]*|iframe\.mediadelivery\.net\/(?:embed|play)\/[^\s"\'<>]+)/i';

        foreach ($sources as $src) {
            $decoded = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match($videoPattern, $decoded, $m)) {
                $normalized = $this->normalizeVideoUrl($m[0]);
                if ($normalized) {
                    return $normalized;
                }
            }
        }

        return null;
    }

    protected function normalizeVideoUrl(string $rawUrl): ?string
    {
        $url = trim(html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $url = rtrim($url, '.,;)\'"\\');
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        // Normalize YouTube live / nocookie / embed to standard watch URL for PlyrVideoPlayer
        if (preg_match('/(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#]*&)?v=|embed\/|live\/|shorts\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/i', $url, $m)) {
            return 'https://www.youtube.com/watch?v=' . $m[1];
        }

        // Normalize player.vimeo.com/video/123456 -> https://vimeo.com/123456 (preserving ?h= privacy hash if present)
        if (preg_match('/player\.vimeo\.com\/video\/(\d+)/i', $url, $m)) {
            $vimeoUrl = 'https://vimeo.com/' . $m[1];
            $query = parse_url($url, PHP_URL_QUERY);
            if (is_string($query)) {
                parse_str($query, $qParams);
                if (! empty($qParams['h']) && is_string($qParams['h'])) {
                    $vimeoUrl .= '?h=' . $qParams['h'];
                }
            }
            return $vimeoUrl;
        }

        return $url;
    }

    /**
     * Extract Google Drive, PDF, Docs, and study material links from HTML content, LearnDash materials, and Elementor.
     *
     * @return array<int, array{title:string,url:string,type:string}>
     */
    protected function extractStudyMaterials(string $serializedMeta, string $postContent, string $materialsField, string $elementorData = '', ?string $videoUrl = null): array
    {
        $materials = [];
        $seenUrls = [];

        $sources = [$postContent];
        if ($serializedMeta !== '') {
            $arr = $this->safeUnserialize($serializedMeta);
            if (is_array($arr) && ! empty($arr[$materialsField]) && is_string($arr[$materialsField])) {
                $sources[] = $arr[$materialsField];
            }
        }
        if ($elementorData !== '') {
            $sources[] = str_replace('\/', '/', $elementorData);
        }

        $addLink = static function (string $rawUrl, string $rawTitle) use (&$materials, &$seenUrls, $videoUrl): void {
            $url = trim(html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $url = rtrim($url, '.,;)\'"\\');
            if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
                return;
            }
            if ($videoUrl && $url === $videoUrl) {
                return;
            }
            // Skip video embed URLs already handled by video player
            if (preg_match('/(youtube\.com|youtu\.be|youtube-nocookie\.com|vimeo\.com)/i', $url)) {
                return;
            }
            if (isset($seenUrls[$url])) {
                return;
            }

            $type = 'link';
            if (str_contains($url, 'drive.google.com') || str_contains($url, 'docs.google.com')) {
                $type = 'google_drive';
            } elseif (preg_match('/\.pdf(\?|$)/i', $url)) {
                $type = 'pdf';
            } elseif (! preg_match('/\.(docx?|pptx?|xlsx?|zip)(\?|$)/i', $url) && ! str_contains($url, 't.me/') && ! str_contains($url, 'telegram.me/') && ! str_contains($url, 'dropbox.com') && ! str_contains($url, 'onedrive')) {
                // Only keep genuine study material links (Drive, Docs, PDF, Office, Telegram, Dropbox, OneDrive, or wp-content/uploads)
                if (! str_contains($url, '/wp-content/uploads/')) {
                    return;
                }
            }

            $title = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($rawTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
            if ($title === '' || mb_strtolower($title) === 'view' || mb_strtolower($title) === 'click here') {
                if ($type === 'google_drive') {
                    $title = str_contains($url, '/folders/') ? 'Lecture Sheet / PDF Folder (Google Drive)' : 'Lecture Sheet / PDF (Google Drive)';
                } elseif ($type === 'pdf') {
                    $title = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'Lecture PDF';
                } elseif (str_contains($url, 't.me/')) {
                    $title = 'Telegram Resource / Poll';
                } else {
                    $title = 'Study Material';
                }
            }

            $seenUrls[$url] = true;
            $materials[] = [
                'title' => $title,
                'url' => $url,
                'type' => $type,
            ];
        };

        foreach ($sources as $src) {
            if (trim($src) === '') {
                continue;
            }
            // 1. Anchor tags with label text
            if (preg_match_all('/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $src, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $addLink($m[1], $m[2]);
                }
            }
            // 2. Bare Google Drive / PDF / Telegram URLs
            if (preg_match_all('/https?:\/\/(?:drive\.google\.com|docs\.google\.com|t\.me)\/[^\s"\'<>]+|https?:\/\/[^\s"\'<>]+\.pdf(?:\?[^\s"\'<>]*)?/i', $src, $urlMatches)) {
                foreach ($urlMatches[0] as $u) {
                    $addLink($u, '');
                }
            }
        }

        return $materials;
    }

    /**
     * Strip embedded iframes, button wrappers, raw HTML tags, and URLs already moved to video_url/attachments.
     *
     * @param array<int, array{title:string,url:string,type:string}> $materials
     */
    protected function cleanLessonNotes(string $postContent, ?string $videoUrl, array $materials): string
    {
        if (trim($postContent) === '') {
            return '';
        }

        $text = html_entity_decode($postContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Remove scripts, styles, iframes, and tg-btn-wrap link buttons (already extracted as attachments)
        $text = preg_replace('/<(script|style|iframe)\b[^>]*>.*?<\/\1>/is', '', $text) ?? $text;
        $text = preg_replace('/<div[^>]*class=["\'][^"\']*tg-btn-wrap[^"\']*["\'][^>]*>.*?<\/div>/is', '', $text) ?? $text;
        // Remove anchor tags whose hrefs were extracted as study materials
        foreach ($materials as $mat) {
            $quoted = preg_quote($mat['url'], '/');
            $text = preg_replace('/<a\s[^>]*href=["\']' . $quoted . '["\'][^>]*>.*?<\/a>/is', '', $text) ?? $text;
            $text = str_replace($mat['url'], '', $text);
        }
        // Remove bare YouTube/Vimeo video URLs already placed into video_url
        if ($videoUrl) {
            $text = preg_replace('/https?:\/\/(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?[^\s"\'<>]+|embed\/[^\s"\'<>]+|live\/[^\s"\'<>]+|shorts\/[^\s"\'<>]+)|youtu\.be\/[^\s"\'<>]+|player\.vimeo\.com\/video\/[^\s"\'<>]+|vimeo\.com\/\d+[^\s"\'<>]*)/i', '', $text) ?? $text;
        }
        // Convert <br> and </p> to newlines, then strip remaining HTML tags
        $text = preg_replace('/<(?:br\s*\/?|\/p|\/div|\/li)>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * @param array<string, string> $meta
     * @param array{price:float,sale_price:?float}|null $wooPrice
     * @return array{price:float,sale_price:?float}
     */
    protected function extractCoursePrice(array $meta, ?array $wooPrice): array
    {
        $price = 0.0;
        $salePrice = null;

        if (! empty($meta['_sfwd-courses'])) {
            $arr = $this->safeUnserialize($meta['_sfwd-courses']);
            if (is_array($arr)) {
                $rawPrice = $arr['sfwd-courses_course_price'] ?? null;
                if (is_string($rawPrice) || is_numeric($rawPrice)) {
                    $clean = preg_replace('/[^0-9.]/', '', (string) $rawPrice);
                    if ($clean !== '' && is_numeric($clean)) {
                        $price = (float) $clean;
                    }
                }
            }
        }

        if ($wooPrice && $wooPrice['price'] > 0) {
            $price = $wooPrice['price'];
            $salePrice = $wooPrice['sale_price'];
        }

        return ['price' => $price, 'sale_price' => $salePrice];
    }

    /**
     * @param array<string, string> $meta
     * @param array{price:float,sale_price:?float}|null $wooPrice
     * @return array{price:float,sale_price:?float}
     */
    protected function extractGroupPrice(array $meta, ?array $wooPrice): array
    {
        $price = 0.0;
        $salePrice = null;

        if (! empty($meta['_groups'])) {
            $arr = $this->safeUnserialize($meta['_groups']);
            if (is_array($arr)) {
                $rawPrice = $arr['groups_group_price'] ?? null;
                if (is_string($rawPrice) || is_numeric($rawPrice)) {
                    $clean = preg_replace('/[^0-9.]/', '', (string) $rawPrice);
                    if ($clean !== '' && is_numeric($clean)) {
                        $price = (float) $clean;
                    }
                }
            }
        }

        if ($wooPrice && $wooPrice['price'] > 0) {
            $price = $wooPrice['price'];
            $salePrice = $wooPrice['sale_price'];
        }

        return ['price' => $price, 'sale_price' => $salePrice];
    }

    protected function resolveThumbnailUrl(PDO $pdo, string $postsT, string $metaT, ?string $thumbIdRaw, string $siteUrl): ?string
    {
        if (! $thumbIdRaw || ! ctype_digit($thumbIdRaw)) {
            return null;
        }
        $thumbId = (int) $thumbIdRaw;

        $stmt = $pdo->prepare("SELECT meta_value FROM {$metaT} WHERE post_id = ? AND meta_key = '_wp_attached_file' LIMIT 1");
        $stmt->execute([$thumbId]);
        $rel = $stmt->fetchColumn();
        if (is_string($rel) && trim($rel) !== '') {
            $rel = ltrim(trim($rel), '/');
            if (str_starts_with($rel, 'http://') || str_starts_with($rel, 'https://')) {
                return $rel;
            }
            return "{$siteUrl}/wp-content/uploads/{$rel}";
        }

        $pStmt = $pdo->prepare("SELECT guid FROM {$postsT} WHERE ID = ? LIMIT 1");
        $pStmt->execute([$thumbId]);
        $guid = $pStmt->fetchColumn();
        return is_string($guid) && trim($guid) !== '' ? trim($guid) : null;
    }

    protected function buildUniqueCourseSlug(string $wpSlug, string $title, int $wpId): string
    {
        $base = Str::slug(urldecode($wpSlug)) ?: Str::slug($title) ?: "course-{$wpId}";
        $base = mb_substr($base, 0, 220);

        $existingByTitle = Course::withTrashed()->where('title', $title)->first();
        if ($existingByTitle) {
            return $existingByTitle->slug;
        }

        $slug = $base;
        $i = 1;
        while (Course::withTrashed()->where('slug', $slug)->where('title', '!=', $title)->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }
        return $slug;
    }

    protected function buildUniqueBundleSlug(string $wpSlug, string $title, int $wpId): string
    {
        $base = Str::slug(urldecode($wpSlug)) ?: Str::slug($title) ?: "bundle-{$wpId}";
        $base = mb_substr($base, 0, 220);

        $existingByTitle = CourseBundle::withTrashed()->where('title', $title)->first();
        if ($existingByTitle) {
            return $existingByTitle->slug;
        }

        $slug = $base;
        $i = 1;
        while (CourseBundle::withTrashed()->where('slug', $slug)->where('title', '!=', $title)->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }
        return $slug;
    }

    /**
     * @return mixed
     */
    protected function safeUnserialize(string $data): mixed
    {
        $trimmed = trim($data);
        if ($trimmed === '') {
            return null;
        }
        try {
            return @unserialize($trimmed, ['allowed_classes' => false]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{host:string,port:int,database:string,username:string,password:string,prefix:string}|null
     */
    protected function parseWpConfig(string $wpConfigPath): ?array
    {
        if ($wpConfigPath === '' || ! is_file($wpConfigPath) || ! is_readable($wpConfigPath)) {
            $this->error("Cannot read wp-config.php at: {$wpConfigPath}");
            return null;
        }

        $content = file_get_contents($wpConfigPath);
        if ($content === false) {
            $this->error('Failed reading wp-config.php');
            return null;
        }

        $extractDefine = static function (string $name, string $src): ?string {
            if (preg_match("/define\s*\(\s*['\"]" . preg_quote($name, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                return $m[1];
            }
            return null;
        };

        $dbName = $extractDefine('DB_NAME', $content);
        $dbUser = $extractDefine('DB_USER', $content);
        $dbPass = $extractDefine('DB_PASSWORD', $content);
        $dbHostRaw = $extractDefine('DB_HOST', $content) ?: '127.0.0.1';
        $prefix = 'wp_';
        if (preg_match('/\$table_prefix\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $content, $pm)) {
            $prefix = $pm[1];
        }

        $host = '127.0.0.1';
        $port = 3306;
        if (str_contains($dbHostRaw, ':')) {
            [$h, $p] = explode(':', $dbHostRaw, 2);
            $host = ($h === 'localhost' || $h === '') ? '127.0.0.1' : $h;
            if (ctype_digit($p)) {
                $port = (int) $p;
            }
        } else {
            $host = ($dbHostRaw === 'localhost' || $dbHostRaw === '') ? '127.0.0.1' : $dbHostRaw;
        }

        if (! $dbName || ! $dbUser) {
            $this->error('Could not parse DB_NAME or DB_USER from wp-config.php');
            return null;
        }

        return [
            'host' => $host,
            'port' => $port,
            'database' => $dbName,
            'username' => $dbUser,
            'password' => $dbPass ?? '',
            'prefix' => $prefix,
        ];
    }
}
