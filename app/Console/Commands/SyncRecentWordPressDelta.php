<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;

class SyncRecentWordPressDelta extends Command
{
    protected $signature = 'sync:wp-recent-delta
                            {--days=7 : Look back window in days on source WordPress}
                            {--apply : Actually import new users, orders, enrollments, and missing lessons without deleting anything}
                            {--wp-config=/home/u825551938/domains/thuhashop.com/public_html/wp-config.php : Path to source WP wp-config.php (read-only)}
                            {--wp-root=/home/u825551938/domains/thuhashop.com/public_html : Source WP root (read-only)}
                            {--site-url=https://thuhashop.com : Source WP URL}';

    protected $description = 'Inspect or safely apply recent incremental delta (users, orders, enrollments, lessons) from thuhashop.com (strictly read-only on source, non-destructive on target).';

    public function handle(): int
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $days = max(1, (int) $this->option('days'));
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        $wpConfig = (string) $this->option('wp-config');
        $wpRoot = rtrim((string) $this->option('wp-root'), '/');
        $apply = (bool) $this->option('apply');

        $conn = $this->parseWpConfig($wpConfig);
        if (! $conn) {
            $this->error("Failed to parse wp-config.php at: {$wpConfig}");
            return self::FAILURE;
        }

        $pdo = new PDO(
            "mysql:host={$conn['host']};port={$conn['port']};dbname={$conn['database']};charset=utf8mb4",
            $conn['username'],
            $conn['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        // Strictly read-only session on source WordPress DB
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');

        $p = $conn['prefix'];
        $postsT = "`{$p}posts`";
        $postmetaT = "`{$p}postmeta`";
        $usersT = "`{$p}users`";

        $this->info("=== WordPress Recent Delta ({$days} days, since {$cutoff}) ===");

        // 1. Recent Users
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$usersT} WHERE user_registered >= ?");
        $stmt->execute([$cutoff]);
        $wpRecentUsers = (int) $stmt->fetchColumn();
        $this->line("WP Users registered since {$cutoff}: {$wpRecentUsers}");
        $this->line('Laravel Users now: ' . DB::table('users')->count());

        // 2. Recent Orders (legacy shop_order + HPOS wc_orders if present)
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$postsT} WHERE post_type = 'shop_order' AND post_date >= ?");
        $stmt->execute([$cutoff]);
        $wpRecentOrdersLegacy = (int) $stmt->fetchColumn();
        $wpRecentOrdersHpos = 0;
        $hasHpos = false;
        try {
            $chk = $pdo->query("SHOW TABLES LIKE '{$p}wc_orders'")->fetchColumn();
            if ($chk) {
                $hasHpos = true;
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$p}wc_orders` WHERE date_created_gmt >= ?");
                $stmt->execute([$cutoff]);
                $wpRecentOrdersHpos = (int) $stmt->fetchColumn();
            }
        } catch (\Throwable) {
        }
        $this->line("WP Orders since {$cutoff}: legacy={$wpRecentOrdersLegacy}, hpos={$wpRecentOrdersHpos} (hasHpos=" . ($hasHpos ? 'yes' : 'no') . ')');
        $this->line('Laravel Orders now: ' . DB::table('orders')->count());

        // 3. Recent Courses / Lessons / Topics / Quizzes
        $stmt = $pdo->prepare(
            "SELECT post_type, COUNT(*) AS cnt
             FROM {$postsT}
             WHERE post_type IN ('sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz', 'groups')
               AND post_status IN ('publish', 'private')
               AND (post_date >= ? OR post_modified >= ?)
             GROUP BY post_type
             ORDER BY post_type"
        );
        $stmt->execute([$cutoff, $cutoff]);
        $recentPosts = $stmt->fetchAll();
        $this->line("WP Curriculum modified/created since {$cutoff}:");
        if (empty($recentPosts)) {
            $this->line('  (none)');
        } else {
            foreach ($recentPosts as $rp) {
                $this->line("  - {$rp['post_type']}: {$rp['cnt']}");
            }
        }

        // List exact recent lessons/topics with titles & course IDs
        $stmt = $pdo->prepare(
            "SELECT p.ID, p.post_type, p.post_title, p.post_name, p.post_content, p.post_date, p.post_modified,
                    pm.meta_value AS wp_course_id
             FROM {$postsT} p
             LEFT JOIN {$postmetaT} pm ON pm.post_id = p.ID AND pm.meta_key = 'course_id'
             WHERE p.post_type IN ('sfwd-lessons', 'sfwd-topic')
               AND p.post_status IN ('publish', 'private')
               AND (p.post_date >= ? OR p.post_modified >= ?)
             ORDER BY p.post_modified DESC
             LIMIT 100"
        );
        $stmt->execute([$cutoff, $cutoff]);
        $recentLessons = $stmt->fetchAll();
        $this->line('Sample recent lessons/topics found: ' . count($recentLessons));
        foreach (array_slice($recentLessons, 0, 20) as $rl) {
            $this->line("  [{$rl['post_type']} #{$rl['ID']}] course#{$rl['wp_course_id']} | {$rl['post_title']} (mod: {$rl['post_modified']})");
        }

        $this->line('Laravel Courses now: ' . DB::table('courses')->whereNull('deleted_at')->count());
        $this->line('Laravel Lessons now: ' . DB::table('lessons')->count());
        $this->line('Laravel Enrollments now: ' . DB::table('enrollments')->count());

        if (! $apply) {
            $this->info('Inspect mode complete. Re-run with --apply to sync all new data safely.');
            return self::SUCCESS;
        }

        $this->info('--- Applying Safe Incremental Sync ---');

        $beforeUsers = DB::table('users')->count();
        $beforeOrders = DB::table('orders')->count();
        $beforeEnroll = DB::table('enrollments')->count();
        $beforeLessons = DB::table('lessons')->count();

        // Step A: Sync new users (idempotent, read-only on source)
        $this->line('[1/4] Syncing new users...');
        Artisan::call('migrate:wordpress-users', [
            '--wp-config' => $wpConfig,
            '--chunk' => 500,
            '--sleep-ms' => 20,
        ]);
        $this->line(trim(Artisan::output()));

        // Step B: Sync new orders (idempotent, read-only on source)
        $this->line('[2/4] Syncing new orders...');
        Artisan::call('migrate:wp-remaining', [
            '--step' => 'orders',
            '--wp-config' => $wpConfig,
            '--wp-root' => $wpRoot,
            '--sleep-ms' => 15,
        ]);
        $this->line(trim(Artisan::output()));

        // Step C: Sync new enrollments (idempotent, read-only on source)
        $this->line('[3/4] Syncing new enrollments...');
        Artisan::call('migrate:learndash-enrollments', [
            '--wp-config' => $wpConfig,
            '--wp-root' => $wpRoot,
            '--chunk' => 500,
            '--sleep-ms' => 15,
        ]);
        $this->line(trim(Artisan::output()));

        // Step D: Safely append any NEW lessons/topics that do not yet exist in Laravel courses (NEVER delete existing!)
        $this->line('[4/4] Adding any missing recent lessons/topics (non-destructive)...');
        $addedLessons = $this->appendMissingRecentLessons($pdo, $postsT, $postmetaT, $recentLessons);

        Cache::increment('public_courses_cache_version');
        Cache::forget('public_categories_with_counts_v1');

        $this->info('=== Sync Summary ===');
        $this->line("Users: {$beforeUsers} -> " . DB::table('users')->count() . ' (+' . (DB::table('users')->count() - $beforeUsers) . ')');
        $this->line("Orders: {$beforeOrders} -> " . DB::table('orders')->count() . ' (+' . (DB::table('orders')->count() - $beforeOrders) . ')');
        $this->line("Enrollments: {$beforeEnroll} -> " . DB::table('enrollments')->count() . ' (+' . (DB::table('enrollments')->count() - $beforeEnroll) . ')');
        $this->line("Lessons: {$beforeLessons} -> " . DB::table('lessons')->count() . " (+{$addedLessons} added safely)");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $recentLessons
     */
    protected function appendMissingRecentLessons(PDO $pdo, string $postsT, string $postmetaT, array $recentLessons): int
    {
        if (empty($recentLessons)) {
            return 0;
        }

        CourseSection::ensurePivotTableExists();

        // Map WP course_id -> WP course slug/title -> Laravel Course
        $wpCourseIds = collect($recentLessons)
            ->pluck('wp_course_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($wpCourseIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($wpCourseIds), '?'));
        $stmt = $pdo->prepare("SELECT ID, post_name, post_title FROM {$postsT} WHERE ID IN ({$placeholders})");
        $stmt->execute($wpCourseIds);
        $wpCourses = $stmt->fetchAll();

        $wpToLaravelCourse = [];
        foreach ($wpCourses as $wc) {
            $slug = (string) $wc['post_name'];
            $title = trim((string) $wc['post_title']);
            $course = Course::where('slug', $slug)->first()
                ?? Course::where('title', $title)->first();
            if ($course) {
                $wpToLaravelCourse[(int) $wc['ID']] = $course;
            }
        }

        $added = 0;
        foreach ($recentLessons as $rl) {
            $wpCourseId = (int) ($rl['wp_course_id'] ?? 0);
            if (! $wpCourseId || ! isset($wpToLaravelCourse[$wpCourseId])) {
                continue;
            }
            $course = $wpToLaravelCourse[$wpCourseId];
            $title = trim((string) $rl['post_title']);
            if ($title === '') {
                continue;
            }

            // Skip if lesson with same title already exists in this course
            $exists = Lesson::where('course_id', $course->id)
                ->where('title', $title)
                ->exists();
            if ($exists) {
                continue;
            }

            // Use the last section in the course (or create a default section)
            $section = $course->sections()->orderByDesc('course_section_course.sort_order')->first();
            if (! $section) {
                $section = CourseSection::create([
                    'course_id' => $course->id,
                    'title' => 'New Lectures',
                    'sort_order' => 1,
                ]);
            }

            // Extract simple video URL from post content or LearnDash meta if available
            $videoUrl = null;
            $content = (string) ($rl['post_content'] ?? '');
            $metaStmt = $pdo->prepare("SELECT meta_value FROM {$postmetaT} WHERE post_id = ? AND meta_key IN ('_sfwd-lessons', '_sfwd-topic') LIMIT 1");
            $metaStmt->execute([(int) $rl['ID']]);
            $ldRaw = $metaStmt->fetchColumn();
            if (is_string($ldRaw) && $ldRaw !== '') {
                $ldArr = @unserialize($ldRaw, ['allowed_classes' => false]);
                if (is_array($ldArr)) {
                    $v = (string) ($ldArr['sfwd-lessons_lesson_video_url'] ?? $ldArr['sfwd-topic_lesson_video_url'] ?? '');
                    if ($v !== '') {
                        $videoUrl = trim($v);
                    }
                }
            }
            if (! $videoUrl && preg_match('#https?://(?:www\.)?(?:youtube\.com|youtu\.be|vimeo\.com)/[^\s"\'<>]+#i', $content, $vm)) {
                $videoUrl = $vm[0];
            }

            $maxSort = (int) (Lesson::where('section_id', $section->id)->max('sort_order') ?? 0);

            Lesson::create([
                'course_id' => $course->id,
                'section_id' => $section->id,
                'title' => $title,
                'slug' => Str::slug($title) . '-' . Str::random(4),
                'content' => $content !== '' ? $content : null,
                'video_url' => $videoUrl,
                'duration_minutes' => 0,
                'is_preview' => false,
                'status' => 'published',
                'sort_order' => $maxSort + 1,
            ]);

            $this->line("  + Added lesson '{$title}' -> Course #{$course->id} ({$course->title})");
            $added++;
        }

        return $added;
    }

    protected function parseWpConfig(string $path): ?array
    {
        if (! is_readable($path)) {
            return null;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }
        $extract = function (string $key) use ($content): ?string {
            if (preg_match("/define\s*\(\s*['\"]{$key}['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $content, $m)) {
                return $m[1];
            }
            return null;
        };
        $db = $extract('DB_NAME');
        $user = $extract('DB_USER');
        $pass = $extract('DB_PASSWORD') ?? '';
        $hostRaw = $extract('DB_HOST') ?? '127.0.0.1';
        $host = $hostRaw;
        $port = 3306;
        if (str_contains($hostRaw, ':') && ! str_contains($hostRaw, '/')) {
            [$host, $p] = explode(':', $hostRaw, 2);
            if (is_numeric($p)) {
                $port = (int) $p;
            }
        }
        $prefix = 'wp_';
        if (preg_match("/\\\$table_prefix\s*=\s*['\"]([^'\"]+)['\"]/", $content, $pm)) {
            $prefix = $pm[1];
        }
        if (! $db || ! $user) {
            return null;
        }
        return [
            'database' => $db,
            'username' => $user,
            'password' => $pass,
            'host' => $host,
            'port' => $port,
            'prefix' => $prefix,
        ];
    }
}
