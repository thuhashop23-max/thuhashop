<?php

namespace App\Console\Commands;

use App\Models\Coupon;
use App\Models\Course;
use App\Models\CourseBundle;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\ExamSubmission;
use App\Models\Order;
use App\Models\Page;
use App\Models\Payment;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;

class MigrateWordPressRemaining extends Command
{
    protected $signature = 'migrate:wp-remaining
                            {--step=inspect : Step to run: inspect, delta, prices-thumbs, coupons, orders, progress, exam-results, comments, pages-teachers, media-rewrite, success-media, sync-all-media, import-all-media, media-audit, all}
                            {--wp-config=/home/u825551938/domains/thuhashop.com/public_html/wp-config.php : Path to source WP wp-config.php (read-only)}
                            {--wp-root=/home/u825551938/domains/thuhashop.com/public_html : Source WP root (read-only)}
                            {--sleep-ms=15 : Throttle delay in ms between chunks to protect live site}';

    protected $description = 'Safely migrate all remaining read-only data (excluding payment gateway credentials) from thuhashop.com';

    private PDO $pdo;
    private string $prefix = 'wp_';
    private string $wpRoot = '';
    private int $sleepUs = 15000;

    /** @var array<int, int> */
    private array $wpUserToLaravel = [];
    /** @var array<int, int> */
    private array $wpCourseToLaravel = [];
    /** @var array<int, int> */
    private array $wpBundleToLaravel = [];
    /** @var array<int, array{course_id:?int, bundle_id:?int}> */
    private array $wpProductToTarget = [];

    public function handle(): int
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $lockFile = storage_path('logs/wp-remaining.lock');
        $lockFp = @fopen($lockFile, 'c+');
        if ($lockFp && ! @flock($lockFp, LOCK_EX | LOCK_NB)) {
            $this->line('Another migrate:wp-remaining run is already in progress; exiting cleanly.');
            return Command::SUCCESS;
        }

        try {
            return $this->executeMigration();
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    protected function executeMigration(): int
    {

        $this->wpRoot = rtrim((string) $this->option('wp-root'), '/');
        $this->sleepUs = max(0, (int) $this->option('sleep-ms')) * 1000;

        $conn = $this->parseWpConfig((string) $this->option('wp-config'));
        if (! $conn) {
            return Command::FAILURE;
        }
        $this->prefix = $conn['prefix'];
        if (! preg_match('/^[A-Za-z0-9_]+$/', $this->prefix)) {
            $this->error('Invalid WP table prefix');
            return Command::FAILURE;
        }

        try {
            $dsn = "mysql:host={$conn['host']};port={$conn['port']};dbname={$conn['database']};charset=utf8mb4";
            $this->pdo = new PDO($dsn, $conn['username'], $conn['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            // STRICTLY READ-ONLY on source WordPress DB — zero writes, zero locks
            $this->pdo->exec('SET SESSION TRANSACTION READ ONLY');
        } catch (\Throwable $e) {
            $this->error('WP DB connection failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $step = strtolower(trim((string) $this->option('step')));
        $report = ['step' => $step, 'started_at' => now()->toIso8601String()];

        if ($step === 'inspect') {
            $report['inspect'] = $this->runInspect();
        } else {
            $stepsToRun = $step === 'all'
                ? ['delta', 'prices-thumbs', 'coupons', 'orders', 'progress', 'exam-results', 'comments', 'pages-teachers', 'media-rewrite']
                : [$step];

            foreach ($stepsToRun as $s) {
                $report[$s] = match ($s) {
                    'delta' => $this->runDelta(),
                    'prices-thumbs' => $this->runPricesAndThumbs(),
                    'coupons' => $this->runCoupons(),
                    'orders' => $this->runOrders(),
                    'progress' => $this->runLessonProgress(),
                    'exam-results' => $this->runExamResults(),
                    'comments' => $this->runComments(),
                    'pages-teachers' => $this->runPagesAndTeachers(),
                    'media-rewrite' => $this->runMediaRewrite(),
                    'success-media' => $this->runSuccessStoryMedia(),
                    'sync-all-media' => $this->runSyncAllMedia(),
                    'import-all-media' => $this->runImportAllMedia(),
                    'media-audit' => $this->runMediaAudit(),
                    'deep-media-verify' => $this->runDeepMediaVerify(),
                    'inspect-sslcommerz' => $this->runInspectSslcommerz(),
                    'import-sslcommerz' => $this->runImportSslcommerz(),
                    default => ['error' => "Unknown step: {$s}"],
                };
            }
        }

        $report['finished_at'] = now()->toIso8601String();
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        @file_put_contents(storage_path("logs/wp-remaining-{$step}.json"), $json);
        $this->line($json);

        return Command::SUCCESS;
    }

    /* =========================================================================
     * STEP 0: READ-ONLY INSPECT
     * ========================================================================= */
    protected function runInspect(): array
    {
        $p = $this->prefix;
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $hasTable = static fn (string $name): bool => in_array($name, $tables, true);

        $info = [
            'wp_users' => (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}users`")->fetchColumn(),
            'laravel_users' => DB::table('users')->count(),
            'wp_courses' => (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}posts` WHERE post_type='sfwd-courses' AND post_status='publish'")->fetchColumn(),
            'wp_products' => (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}posts` WHERE post_type='product' AND post_status='publish'")->fetchColumn(),
            'wp_coupons' => (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}posts` WHERE post_type='shop_coupon' AND post_status='publish'")->fetchColumn(),
            'wp_legacy_orders' => (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}posts` WHERE post_type='shop_order'")->fetchColumn(),
            'has_hpos_wc_orders' => $hasTable("{$p}wc_orders"),
            'wp_hpos_orders' => $hasTable("{$p}wc_orders")
                ? (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}wc_orders` WHERE type='shop_order'")->fetchColumn()
                : 0,
            'has_ld_activity' => $hasTable("{$p}learndash_user_activity"),
            'ld_lesson_completed' => $hasTable("{$p}learndash_user_activity")
                ? (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}learndash_user_activity` WHERE activity_type IN ('lesson','topic') AND activity_status=1")->fetchColumn()
                : 0,
            'ld_quiz_completed' => $hasTable("{$p}learndash_user_activity")
                ? (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}learndash_user_activity` WHERE activity_type='quiz' AND activity_status=1")->fetchColumn()
                : 0,
            'has_pro_quiz_stat_ref' => $hasTable("{$p}learndash_pro_quiz_statistic_ref"),
            'pro_quiz_stat_refs' => $hasTable("{$p}learndash_pro_quiz_statistic_ref")
                ? (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}learndash_pro_quiz_statistic_ref`")->fetchColumn()
                : 0,
            'wp_policy_pages' => $this->pdo->query(
                "SELECT ID, post_title, post_name FROM `{$p}posts` WHERE post_type='page' AND post_status='publish' AND (LOWER(post_name) LIKE '%term%' OR LOWER(post_name) LIKE '%privacy%' OR LOWER(post_name) LIKE '%refund%' OR LOWER(post_name) LIKE '%return%' OR LOWER(post_name) LIKE '%about%' OR LOWER(post_name) LIKE '%contact%' OR LOWER(post_name) LIKE '%faq%' OR LOWER(post_title) LIKE '%term%' OR LOWER(post_title) LIKE '%privacy%' OR LOWER(post_title) LIKE '%refund%' OR LOWER(post_title) LIKE '%about%' OR LOWER(post_title) LIKE '%contact%') LIMIT 30"
            )->fetchAll(),
            'wp_blog_posts' => (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}posts` WHERE post_type='post' AND post_status='publish'")->fetchColumn(),
            'wp_lesson_comments' => (int) $this->pdo->query(
                "SELECT COUNT(*) FROM `{$p}comments` c INNER JOIN `{$p}posts` p ON p.ID = c.comment_post_ID WHERE c.comment_approved = '1' AND p.post_type IN ('sfwd-lessons','sfwd-topic')"
            )->fetchColumn(),
            'wp_order_coupon_items' => $hasTable("{$p}woocommerce_order_items")
                ? (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}woocommerce_order_items` WHERE order_item_type='coupon'")->fetchColumn()
                : 0,
            'wp_extra_tables' => array_values(array_filter($tables, static function (string $t): bool {
                return (bool) preg_match('/affiliate|slicewp|zoom|webinar|live|routine|presto|tutor|learndash/i', $t);
            })),
            'laravel_current' => [
                'users' => DB::table('users')->count(),
                'courses' => DB::table('courses')->count(),
                'course_bundles' => DB::table('course_bundles')->count(),
                'lessons' => DB::table('lessons')->count(),
                'enrollments' => DB::table('enrollments')->count(),
                'exams' => DB::table('exams')->count(),
                'exam_questions' => DB::table('exam_questions')->count(),
                'courses_without_thumb' => DB::table('courses')->whereNull('thumbnail')->orWhere('thumbnail', '')->count(),
                'courses_zero_price' => DB::table('courses')->where('price', '<=', 0)->count(),
                'bundles_without_thumb' => DB::table('course_bundles')->whereNull('thumbnail')->orWhere('thumbnail', '')->count(),
                'bundles_zero_price' => DB::table('course_bundles')->where('regular_price', '<=', 0)->count(),
                'orders' => DB::table('orders')->count(),
                'coupons' => DB::table('coupons')->count(),
                'coupon_usages' => Schema::hasTable('coupon_usages') ? DB::table('coupon_usages')->count() : 0,
                'lesson_progress' => DB::table('lesson_progress')->count(),
                'lesson_comments' => Schema::hasTable('lesson_comments') ? DB::table('lesson_comments')->count() : 0,
                'exam_submissions' => DB::table('exam_submissions')->count(),
                'teacher_profiles' => DB::table('teacher_profiles')->count(),
                'pages' => DB::table('pages')->count(),
                'courses_with_wp_urls' => DB::table('courses')->where('description', 'like', '%thuhashop.com/wp-content/uploads/%')->count(),
                'lessons_with_wp_urls' => DB::table('lessons')->where('content', 'like', '%thuhashop.com/wp-content/uploads/%')->count(),
            ],
        ];

        return $info;
    }

    /* =========================================================================
     * STEP 1: DELTA SYNC (New Users, Enrollments, Admins)
     * ========================================================================= */
    protected function runDelta(): array
    {
        $wpConfig = (string) $this->option('wp-config');
        $beforeUsers = DB::table('users')->count();
        $beforeEnroll = DB::table('enrollments')->count();

        Artisan::call('migrate:wordpress-users', [
            '--wp-config' => $wpConfig,
            '--chunk' => 500,
            '--sleep-ms' => 20,
        ]);

        Artisan::call('migrate:learndash-enrollments', [
            '--wp-config' => $wpConfig,
            '--wp-root' => $this->wpRoot,
            '--chunk' => 500,
            '--sleep-ms' => 15,
        ]);

        Artisan::call('sync:wordpress-admins', [
            '--wp-config' => $wpConfig,
        ]);

        return [
            'users_before' => $beforeUsers,
            'users_after' => DB::table('users')->count(),
            'enrollments_before' => $beforeEnroll,
            'enrollments_after' => DB::table('enrollments')->count(),
            'admins_now' => DB::table('users')->where('role', User::ROLE_ADMIN)->count(),
        ];
    }

    /* =========================================================================
     * STEP 2: REMAINING COURSE/BUNDLE THUMBNAILS & REAL WOOCOMMERCE PRICES
     * ========================================================================= */
    protected function runPricesAndThumbs(): array
    {
        $wpConfig = (string) $this->option('wp-config');
        Artisan::call('migrate:learndash-enrollments', [
            '--wp-config' => $wpConfig,
            '--wp-root' => $this->wpRoot,
            '--thumbnails-only' => true,
        ]);

        $this->ensureCourseAndBundleMaps();
        $this->ensureProductMap();

        $p = $this->prefix;
        $postsT = "`{$p}posts`";
        $postmetaT = "`{$p}postmeta`";

        $coursesPriceUpdated = 0;
        $bundlesPriceUpdated = 0;

        // 1. Load all published WooCommerce product prices
        $prodRows = $this->pdo->query(
            "SELECT pm.post_id, pm.meta_key, pm.meta_value
             FROM {$postmetaT} pm
             INNER JOIN {$postsT} p ON p.ID = pm.post_id
             WHERE p.post_type = 'product' AND p.post_status = 'publish'
               AND pm.meta_key IN ('_regular_price', '_sale_price', '_price')"
        )->fetchAll();

        $prodPrices = [];
        foreach ($prodRows as $r) {
            $pid = (int) $r['post_id'];
            $val = is_numeric($r['meta_value']) ? (float) $r['meta_value'] : null;
            if ($val !== null) {
                $prodPrices[$pid][$r['meta_key']] = $val;
            }
        }

        // Apply product prices to mapped courses & bundles
        foreach ($this->wpProductToTarget as $wpProdId => $target) {
            $pp = $prodPrices[$wpProdId] ?? null;
            if (! $pp) {
                continue;
            }
            $regular = $pp['_regular_price'] ?? ($pp['_price'] ?? 0);
            $sale = $pp['_sale_price'] ?? null;
            if ($regular <= 0 && ($pp['_price'] ?? 0) > 0) {
                $regular = $pp['_price'];
            }
            if ($regular <= 0) {
                continue;
            }

            if (! empty($target['course_id'])) {
                $c = DB::table('courses')->where('id', $target['course_id'])->first(['id', 'price', 'sale_price']);
                if ($c && ((float) $c->price <= 0)) {
                    $update = ['price' => $regular, 'updated_at' => now()];
                    if ($sale !== null && $sale > 0 && $sale < $regular) {
                        $update['sale_price'] = $sale;
                    }
                    DB::table('courses')->where('id', $c->id)->update($update);
                    $coursesPriceUpdated++;
                }
            }

            if (! empty($target['bundle_id'])) {
                $b = DB::table('course_bundles')->where('id', $target['bundle_id'])->first(['id', 'regular_price', 'sale_price']);
                if ($b && ((float) $b->regular_price <= 0)) {
                    $effectiveSale = ($sale !== null && $sale > 0 && $sale < $regular) ? $sale : $regular;
                    DB::table('course_bundles')->where('id', $b->id)->update([
                        'regular_price' => $regular,
                        'sale_price' => $effectiveSale,
                        'updated_at' => now(),
                    ]);
                    $bundlesPriceUpdated++;
                }
            }
        }

        // 2. Fallback: LearnDash _sfwd-courses / _groups price meta
        $ldPriceRows = $this->pdo->query(
            "SELECT post_id, meta_key, meta_value FROM {$postmetaT} WHERE meta_key IN ('_sfwd-courses', '_groups')"
        )->fetchAll();

        foreach ($ldPriceRows as $r) {
            $pid = (int) $r['post_id'];
            $arr = @unserialize((string) $r['meta_value'], ['allowed_classes' => false]);
            if (! is_array($arr)) {
                continue;
            }
            if ($r['meta_key'] === '_sfwd-courses' && isset($this->wpCourseToLaravel[$pid])) {
                $rawPrice = $arr['sfwd-courses_course_price'] ?? null;
                $numPrice = $this->parseNumericPrice($rawPrice);
                if ($numPrice > 0) {
                    $c = DB::table('courses')->where('id', $this->wpCourseToLaravel[$pid])->first(['id', 'price']);
                    if ($c && (float) $c->price <= 0) {
                        DB::table('courses')->where('id', $c->id)->update(['price' => $numPrice, 'updated_at' => now()]);
                        $coursesPriceUpdated++;
                    }
                }
            } elseif ($r['meta_key'] === '_groups' && isset($this->wpBundleToLaravel[$pid])) {
                $rawPrice = $arr['groups_group_price'] ?? null;
                $numPrice = $this->parseNumericPrice($rawPrice);
                if ($numPrice > 0) {
                    $b = DB::table('course_bundles')->where('id', $this->wpBundleToLaravel[$pid])->first(['id', 'regular_price']);
                    if ($b && (float) $b->regular_price <= 0) {
                        DB::table('course_bundles')->where('id', $b->id)->update([
                            'regular_price' => $numPrice,
                            'sale_price' => $numPrice,
                            'updated_at' => now(),
                        ]);
                        $bundlesPriceUpdated++;
                    }
                }
            }
        }

        return [
            'courses_price_updated' => $coursesPriceUpdated,
            'bundles_price_updated' => $bundlesPriceUpdated,
            'courses_with_thumb_now' => DB::table('courses')->whereNotNull('thumbnail')->where('thumbnail', '!=', '')->count(),
            'bundles_with_thumb_now' => DB::table('course_bundles')->whereNotNull('thumbnail')->where('thumbnail', '!=', '')->count(),
            'courses_priced_now' => DB::table('courses')->where('price', '>', 0)->count(),
            'bundles_priced_now' => DB::table('course_bundles')->where('regular_price', '>', 0)->count(),
        ];
    }

    /* =========================================================================
     * STEP 3: WOOCOMMERCE COUPONS
     * ========================================================================= */
    protected function runCoupons(): array
    {
        $this->ensureCourseAndBundleMaps();
        $this->ensureProductMap();

        $p = $this->prefix;
        $wpCoupons = $this->pdo->query(
            "SELECT ID, post_title, post_excerpt, post_date
             FROM `{$p}posts`
             WHERE post_type = 'shop_coupon' AND post_status = 'publish'
             ORDER BY ID ASC"
        )->fetchAll();

        if (empty($wpCoupons)) {
            return ['wp_coupons_found' => 0, 'imported' => 0, 'skipped' => 0];
        }

        $ids = array_map(static fn ($r) => (int) $r['ID'], $wpCoupons);
        $in = implode(',', $ids);
        $metaRows = $this->pdo->query(
            "SELECT post_id, meta_key, meta_value FROM `{$p}postmeta` WHERE post_id IN ({$in})"
        )->fetchAll();
        $metaByCoupon = [];
        foreach ($metaRows as $mr) {
            $metaByCoupon[(int) $mr['post_id']][(string) $mr['meta_key']] = (string) ($mr['meta_value'] ?? '');
        }

        $creatorId = User::where('role', User::ROLE_ADMIN)->value('id');
        $imported = 0;
        $skipped = 0;
        $now = now()->toDateTimeString();

        foreach ($wpCoupons as $wc) {
            $cid = (int) $wc['ID'];
            $code = strtoupper(trim((string) $wc['post_title']));
            if ($code === '' || strlen($code) > 50) {
                $skipped++;
                continue;
            }
            if (DB::table('coupons')->where('code', $code)->exists()) {
                $skipped++;
                continue;
            }

            $m = $metaByCoupon[$cid] ?? [];
            $wpType = $m['discount_type'] ?? 'fixed_cart';
            $discountType = str_contains($wpType, 'percent') ? Coupon::TYPE_PERCENTAGE : Coupon::TYPE_FIXED;
            $amount = is_numeric($m['coupon_amount'] ?? null) ? (float) $m['coupon_amount'] : 0;
            if ($amount <= 0) {
                $skipped++;
                continue;
            }

            $usageLimit = is_numeric($m['usage_limit'] ?? null) && (int) $m['usage_limit'] > 0 ? (int) $m['usage_limit'] : null;
            $perUser = is_numeric($m['usage_limit_per_user'] ?? null) && (int) $m['usage_limit_per_user'] > 0 ? (int) $m['usage_limit_per_user'] : 1;
            $timesUsed = is_numeric($m['usage_count'] ?? null) ? max(0, (int) $m['usage_count']) : 0;
            $minAmount = is_numeric($m['minimum_amount'] ?? null) && (float) $m['minimum_amount'] > 0 ? (float) $m['minimum_amount'] : null;

            $expiry = null;
            if (! empty($m['date_expires']) && is_numeric($m['date_expires']) && (int) $m['date_expires'] > 0) {
                $expiry = date('Y-m-d H:i:s', (int) $m['date_expires']);
            } elseif (! empty($m['expiry_date'])) {
                $ts = strtotime($m['expiry_date']);
                if ($ts !== false) {
                    $expiry = date('Y-m-d 23:59:59', $ts);
                }
            }

            // Linked products -> courses
            $linkedCourseIds = [];
            if (! empty($m['product_ids'])) {
                foreach (explode(',', $m['product_ids']) as $rawPid) {
                    $wpPid = (int) trim($rawPid);
                    if (isset($this->wpProductToTarget[$wpPid]['course_id']) && $this->wpProductToTarget[$wpPid]['course_id']) {
                        $linkedCourseIds[] = $this->wpProductToTarget[$wpPid]['course_id'];
                    }
                }
                $linkedCourseIds = array_values(array_unique($linkedCourseIds));
            }

            $scopeType = ! empty($linkedCourseIds) ? Coupon::SCOPE_COURSE : Coupon::SCOPE_ALL;
            $isActive = ($expiry === null || strtotime($expiry) > time());

            $newCouponId = DB::table('coupons')->insertGetId([
                'code' => $code,
                'title' => trim((string) ($wc['post_excerpt'] ?: "Promo {$code}")),
                'description' => trim((string) ($wc['post_excerpt'] ?? '')) ?: null,
                'discount_type' => $discountType,
                'discount_amount' => $amount,
                'max_discount_amount' => null,
                'min_order_amount' => $minAmount,
                'scope_type' => $scopeType,
                'user_restriction_type' => Coupon::USER_ALL,
                'restricted_user_id' => null,
                'usage_limit' => $usageLimit,
                'usage_limit_per_user' => $perUser,
                'times_used' => $timesUsed,
                'start_date' => null,
                'expiry_date' => $expiry,
                'is_active' => $isActive,
                'created_by' => $creatorId,
                'created_at' => $this->sanitizeTs($wc['post_date'] ?? null, $now),
                'updated_at' => $now,
            ]);

            if (! empty($linkedCourseIds)) {
                $pivots = array_map(static fn ($lcid) => [
                    'coupon_id' => $newCouponId,
                    'course_id' => $lcid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $linkedCourseIds);
                DB::table('coupon_courses')->insertOrIgnore($pivots);
            }

            $imported++;
        }

        return [
            'wp_coupons_found' => count($wpCoupons),
            'imported' => $imported,
            'skipped' => $skipped,
            'total_coupons_now' => DB::table('coupons')->count(),
        ];
    }

    /* =========================================================================
     * STEP 4: WOOCOMMERCE ORDERS & PAYMENTS (HPOS + Legacy Support)
     * ========================================================================= */
    protected function runOrders(): array
    {
        $this->ensureUserMap();
        $this->ensureCourseAndBundleMaps();
        $this->ensureProductMap();

        $p = $this->prefix;
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $useHpos = in_array("{$p}wc_orders", $tables, true)
            && (int) $this->pdo->query("SELECT COUNT(*) FROM `{$p}wc_orders` WHERE type='shop_order'")->fetchColumn() > 0;

        $hasBundleIdCol = Schema::hasColumn('orders', 'bundle_id');
        $hasCouponCols = Schema::hasColumn('orders', 'coupon_id');
        $hasCouponUsagesT = Schema::hasTable('coupon_usages');
        $couponByCode = [];
        foreach (DB::table('coupons')->select('id', 'code')->cursor() as $cp) {
            $couponByCode[strtoupper(trim((string) $cp->code))] = (int) $cp->id;
        }
        $fallbackCourseId = (int) (DB::table('courses')->value('id') ?? 0);
        if ($fallbackCourseId <= 0) {
            return ['error' => 'No courses in Laravel DB'];
        }

        // Preload bundle -> first course map so orders.course_id (NOT NULL) is always valid
        $bundleFirstCourse = [];
        foreach (DB::table('bundle_courses')->orderBy('sort_order')->get(['bundle_id', 'course_id']) as $bc) {
            if (! isset($bundleFirstCourse[(int) $bc->bundle_id])) {
                $bundleFirstCourse[(int) $bc->bundle_id] = (int) $bc->course_id;
            }
        }

        // Preload existing WP order numbers
        $existingOrderNos = [];
        foreach (DB::table('orders')->where('order_number', 'like', 'WP-%')->pluck('order_number') as $on) {
            $existingOrderNos[$on] = true;
        }

        // Preload Laravel user email/phone fallback map + first enrolled course for fast O(1) lookup
        $userByEmail = [];
        $userByPhone = [];
        foreach (DB::table('users')->select('id', 'email', 'phone')->cursor() as $u) {
            if ($u->email) {
                $userByEmail[strtolower(trim($u->email))] = (int) $u->id;
            }
            if ($u->phone) {
                $userByPhone[$u->phone] = (int) $u->id;
            }
        }
        $userFirstCourse = [];
        foreach (DB::table('enrollments')->select('user_id', 'course_id')->cursor() as $en) {
            if (! isset($userFirstCourse[(int) $en->user_id])) {
                $userFirstCourse[(int) $en->user_id] = (int) $en->course_id;
            }
        }

        $hasOrderItemsT = in_array("{$p}woocommerce_order_items", $tables, true);
        $hasOrderItemMetaT = in_array("{$p}woocommerce_order_itemmeta", $tables, true);

        $chunkSize = 500;
        $lastOrderId = 0;
        $scanned = 0;
        $imported = 0;
        $skippedExisting = 0;
        $skippedNoUser = 0;
        $now = now()->toDateTimeString();

        while (true) {
            if ($useHpos) {
                $stmt = $this->pdo->prepare(
                    "SELECT id, status, total_amount, customer_id, billing_email, payment_method, payment_method_title, transaction_id, date_created_gmt
                     FROM `{$p}wc_orders`
                     WHERE type = 'shop_order' AND id > ?
                     ORDER BY id ASC
                     LIMIT {$chunkSize}"
                );
                $stmt->execute([$lastOrderId]);
                $rows = $stmt->fetchAll();
            } else {
                $stmt = $this->pdo->prepare(
                    "SELECT ID AS id, post_status AS status, post_date AS date_created_gmt
                     FROM `{$p}posts`
                     WHERE post_type = 'shop_order' AND ID > ?
                     ORDER BY ID ASC
                     LIMIT {$chunkSize}"
                );
                $stmt->execute([$lastOrderId]);
                $rows = $stmt->fetchAll();
            }

            if (empty($rows)) {
                break;
            }

            $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
            $lastOrderId = end($ids);
            $in = implode(',', $ids);

            // Load legacy postmeta if not HPOS (or HPOS billing phone)
            $orderMeta = [];
            if (! $useHpos) {
                $mRows = $this->pdo->query(
                    "SELECT post_id, meta_key, meta_value FROM `{$p}postmeta`
                     WHERE post_id IN ({$in})
                       AND meta_key IN ('_customer_user','_order_total','_cart_discount','_payment_method','_payment_method_title','_transaction_id','_billing_email','_billing_phone')"
                )->fetchAll();
                foreach ($mRows as $mr) {
                    $orderMeta[(int) $mr['post_id']][(string) $mr['meta_key']] = (string) ($mr['meta_value'] ?? '');
                }
            } else {
                if (in_array("{$p}wc_order_addresses", $tables, true)) {
                    $aRows = $this->pdo->query(
                        "SELECT order_id, phone FROM `{$p}wc_order_addresses` WHERE order_id IN ({$in}) AND address_type='billing'"
                    )->fetchAll();
                    foreach ($aRows as $ar) {
                        $orderMeta[(int) $ar['order_id']]['_billing_phone'] = (string) ($ar['phone'] ?? '');
                    }
                }
            }

            // Load order line items -> product_id & coupon items -> code/discount
            $orderProducts = [];
            $orderCoupons = [];
            if ($hasOrderItemsT && $hasOrderItemMetaT) {
                $itemRows = $this->pdo->query(
                    "SELECT oi.order_id, oim.meta_value AS product_id
                     FROM `{$p}woocommerce_order_items` oi
                     INNER JOIN `{$p}woocommerce_order_itemmeta` oim ON oim.order_item_id = oi.order_item_id
                     WHERE oi.order_id IN ({$in}) AND oi.order_item_type = 'line_item' AND oim.meta_key = '_product_id'"
                )->fetchAll();
                foreach ($itemRows as $ir) {
                    $orderProducts[(int) $ir['order_id']][] = (int) $ir['product_id'];
                }

                $couponRows = $this->pdo->query(
                    "SELECT oi.order_id, oi.order_item_name AS code, oim.meta_value AS discount_amount
                     FROM `{$p}woocommerce_order_items` oi
                     LEFT JOIN `{$p}woocommerce_order_itemmeta` oim
                       ON oim.order_item_id = oi.order_item_id AND oim.meta_key = 'discount_amount'
                     WHERE oi.order_id IN ({$in}) AND oi.order_item_type = 'coupon'"
                )->fetchAll();
                foreach ($couponRows as $cr) {
                    $oid = (int) $cr['order_id'];
                    if (! isset($orderCoupons[$oid])) {
                        $orderCoupons[$oid] = [
                            'code' => strtoupper(trim((string) ($cr['code'] ?? ''))),
                            'discount' => is_numeric($cr['discount_amount'] ?? null) ? (float) $cr['discount_amount'] : 0.0,
                        ];
                    }
                }
            }

            foreach ($rows as $row) {
                $scanned++;
                $wpOid = (int) $row['id'];
                $orderNo = 'WP-' . $wpOid;
                if (isset($existingOrderNos[$orderNo])) {
                    $skippedExisting++;
                    continue;
                }

                $m = $orderMeta[$wpOid] ?? [];
                $wpCustId = $useHpos ? (int) ($row['customer_id'] ?? 0) : (int) ($m['_customer_user'] ?? 0);
                $billingEmail = strtolower(trim((string) ($useHpos ? ($row['billing_email'] ?? '') : ($m['_billing_email'] ?? ''))));
                $billingPhoneRaw = (string) ($m['_billing_phone'] ?? '');
                $billingPhone = $billingPhoneRaw ? User::normalizePhone($billingPhoneRaw) : null;

                $laravelUserId = null;
                if ($wpCustId > 0 && isset($this->wpUserToLaravel[$wpCustId])) {
                    $laravelUserId = $this->wpUserToLaravel[$wpCustId];
                } elseif ($billingEmail !== '' && isset($userByEmail[$billingEmail])) {
                    $laravelUserId = $userByEmail[$billingEmail];
                } elseif ($billingPhone && isset($userByPhone[$billingPhone])) {
                    $laravelUserId = $userByPhone[$billingPhone];
                }

                if (! $laravelUserId) {
                    $skippedNoUser++;
                    continue;
                }

                // Resolve course_id & bundle_id from order's products
                $courseId = null;
                $bundleId = null;
                foreach ($orderProducts[$wpOid] ?? [] as $wpProdId) {
                    if (isset($this->wpProductToTarget[$wpProdId])) {
                        $t = $this->wpProductToTarget[$wpProdId];
                        if (! $bundleId && ! empty($t['bundle_id'])) {
                            $bundleId = $t['bundle_id'];
                        }
                        if (! $courseId && ! empty($t['course_id'])) {
                            $courseId = $t['course_id'];
                        }
                    }
                }
                if (! $courseId && $bundleId && isset($bundleFirstCourse[$bundleId])) {
                    $courseId = $bundleFirstCourse[$bundleId];
                }
                if (! $courseId) {
                    // Fallback to student's first enrolled course or platform fallback
                    $courseId = $userFirstCourse[$laravelUserId] ?? $fallbackCourseId;
                }

                $finalAmount = (float) ($useHpos ? ($row['total_amount'] ?? 0) : ($m['_order_total'] ?? 0));
                $discount = (float) ($m['_cart_discount'] ?? 0);
                $originalPrice = max($finalAmount, $finalAmount + $discount);

                [$payStatus, $ordStatus, $paymentRowStatus] = $this->mapWooOrderStatus((string) ($row['status'] ?? ''));

                $pmRaw = strtolower((string) ($useHpos ? ($row['payment_method'] ?? '') : ($m['_payment_method'] ?? '')));
                $paymentMethod = $this->normalizePaymentMethod($pmRaw, $finalAmount);
                $trxRef = trim((string) ($useHpos ? ($row['transaction_id'] ?? '') : ($m['_transaction_id'] ?? '')));
                $createdAt = $this->sanitizeTs($row['date_created_gmt'] ?? null, $now);

                $couponUsed = $orderCoupons[$wpOid] ?? null;
                $couponCode = ($couponUsed && $couponUsed['code'] !== '') ? mb_substr($couponUsed['code'], 0, 50) : null;
                $couponId = ($couponCode && isset($couponByCode[$couponCode])) ? $couponByCode[$couponCode] : null;
                $couponDiscount = $couponUsed ? max(0.0, $couponUsed['discount']) : 0.0;
                if ($discount <= 0 && $couponDiscount > 0) {
                    $discount = $couponDiscount;
                    $originalPrice = max($finalAmount, $finalAmount + $discount);
                }

                $orderInsert = [
                    'order_number' => $orderNo,
                    'user_id' => $laravelUserId,
                    'course_id' => $courseId,
                    'original_price' => $originalPrice,
                    'discount_amount' => $discount,
                    'final_amount' => $finalAmount,
                    'payment_status' => $payStatus,
                    'order_status' => $ordStatus,
                    'payment_method' => $paymentMethod,
                    'notes' => 'Migrated from thuhashop.com (WC #' . $wpOid . ')',
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
                if ($hasBundleIdCol) {
                    $orderInsert['bundle_id'] = $bundleId;
                }
                if ($hasCouponCols && $couponId) {
                    $orderInsert['coupon_id'] = $couponId;
                    $orderInsert['coupon_code'] = $couponCode;
                    $orderInsert['coupon_discount'] = $couponDiscount;
                }

                $newOrderId = DB::table('orders')->insertGetId($orderInsert);
                $existingOrderNos[$orderNo] = true;

                if ($hasCouponUsagesT && $couponId && $payStatus === Order::PAYMENT_PAID) {
                    DB::table('coupon_usages')->insert([
                        'coupon_id' => $couponId,
                        'user_id' => $laravelUserId,
                        'order_id' => $newOrderId,
                        'discount_amount' => $couponDiscount,
                        'created_at' => $createdAt,
                        'updated_at' => $createdAt,
                    ]);
                }

                DB::table('order_items')->insert([
                    'order_id' => $newOrderId,
                    'course_id' => $courseId,
                    'price' => $finalAmount,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);

                if ($finalAmount > 0 || $payStatus === Order::PAYMENT_PAID) {
                    DB::table('payments')->insert([
                        'order_id' => $newOrderId,
                        'transaction_ref' => $trxRef !== '' ? $trxRef : $orderNo,
                        'sender_phone' => $billingPhone,
                        'amount' => $finalAmount,
                        'payment_method' => $paymentMethod,
                        'status' => $paymentRowStatus,
                        'verified_at' => $payStatus === Order::PAYMENT_PAID ? $createdAt : null,
                        'notes' => 'Imported WooCommerce order #' . $wpOid,
                        'created_at' => $createdAt,
                        'updated_at' => $createdAt,
                    ]);
                }

                $imported++;
            }

            if ($this->sleepUs > 0) {
                usleep($this->sleepUs);
            }
        }

        return [
            'storage_mode' => $useHpos ? 'HPOS' : 'legacy_posts',
            'scanned' => $scanned,
            'imported' => $imported,
            'skipped_existing' => $skippedExisting,
            'skipped_no_user' => $skippedNoUser,
            'total_orders_now' => DB::table('orders')->count(),
            'total_paid_revenue_now' => round((float) DB::table('orders')->where('payment_status', Order::PAYMENT_PAID)->sum('final_amount'), 2),
        ];
    }

    /* =========================================================================
     * STEP 5: LEARNDASH LESSON COMPLETION PROGRESS
     * ========================================================================= */
    protected function runLessonProgress(): array
    {
        $p = $this->prefix;
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if (! in_array("{$p}learndash_user_activity", $tables, true)) {
            return ['skipped' => 'learndash_user_activity table not present'];
        }

        $this->ensureUserMap();
        $this->ensureCourseAndBundleMaps();

        [$laravelLessonsByCourseSlug, $laravelLessonsByCourseTitle, $wpLessonMeta] = $this->buildWpLessonToLaravelMap();

        // Preload existing lesson_progress pairs
        $existingPairs = [];
        foreach (DB::table('lesson_progress')->select('user_id', 'lesson_id')->cursor() as $lp) {
            $existingPairs["{$lp->user_id}:{$lp->lesson_id}"] = true;
        }

        $lastActId = 0;
        $chunkSize = 2000;
        $scanned = 0;
        $inserted = 0;
        $unmatched = 0;
        $now = now()->toDateTimeString();

        while (true) {
            $stmt = $this->pdo->prepare(
                "SELECT activity_id, user_id, post_id, course_id, activity_completed, activity_updated
                 FROM `{$p}learndash_user_activity`
                 WHERE activity_id > ? AND activity_type IN ('lesson','topic') AND activity_status = 1
                 ORDER BY activity_id ASC
                 LIMIT {$chunkSize}"
            );
            $stmt->execute([$lastActId]);
            $rows = $stmt->fetchAll();
            if (empty($rows)) {
                break;
            }

            $batch = [];
            foreach ($rows as $r) {
                $scanned++;
                $lastActId = (int) $r['activity_id'];
                $wpUid = (int) $r['user_id'];
                $wpCid = (int) $r['course_id'];
                $wpLid = (int) $r['post_id'];

                $laravelUid = $this->wpUserToLaravel[$wpUid] ?? null;
                $laravelCid = $this->wpCourseToLaravel[$wpCid] ?? null;
                if (! $laravelUid || ! $laravelCid || ! isset($wpLessonMeta[$wpLid])) {
                    $unmatched++;
                    continue;
                }

                $lm = $wpLessonMeta[$wpLid];
                $laravelLid = $laravelLessonsByCourseSlug["{$laravelCid}:{$lm['slug']}"]
                    ?? $laravelLessonsByCourseTitle["{$laravelCid}:{$lm['title']}"]
                    ?? null;

                if (! $laravelLid) {
                    $unmatched++;
                    continue;
                }

                $pair = "{$laravelUid}:{$laravelLid}";
                if (isset($existingPairs[$pair])) {
                    continue;
                }
                $existingPairs[$pair] = true;

                $ts = (int) ($r['activity_completed'] ?: $r['activity_updated'] ?: 0);
                $dt = $ts > 946684800 ? date('Y-m-d H:i:s', $ts) : $now;

                $batch[] = [
                    'user_id' => $laravelUid,
                    'course_id' => $laravelCid,
                    'lesson_id' => $laravelLid,
                    'is_completed' => true,
                    'completed_at' => $dt,
                    'last_accessed_at' => $dt,
                    'created_at' => $dt,
                    'updated_at' => $dt,
                ];
            }

            if (! empty($batch)) {
                foreach (array_chunk($batch, 500) as $c) {
                    $inserted += DB::table('lesson_progress')->insertOrIgnore($c);
                }
            }

            if ($this->sleepUs > 0) {
                usleep($this->sleepUs);
            }
        }

        return [
            'scanned' => $scanned,
            'inserted' => $inserted,
            'unmatched' => $unmatched,
            'total_lesson_progress_now' => DB::table('lesson_progress')->count(),
        ];
    }

    /* =========================================================================
     * STEP 6: LEARNDASH EXAM SUBMISSIONS / SCORE HISTORY & LEADERBOARD
     * ========================================================================= */
    protected function runExamResults(): array
    {
        $p = $this->prefix;
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if (! in_array("{$p}learndash_user_activity", $tables, true)) {
            return ['skipped' => 'learndash_user_activity table not present'];
        }

        ExamQuestion::ensureMeritSchema();
        $this->ensureUserMap();

        // Build WP sfwd-quiz ID -> Laravel exam [id, total_marks, total_questions]
        $examsBySlug = [];
        $examsByTitle = [];
        foreach (DB::table('exams')->select('id', 'slug', 'title', 'total_marks')->cursor() as $ex) {
            $row = ['id' => (int) $ex->id, 'total_marks' => (float) $ex->total_marks];
            if ($ex->slug) {
                $examsBySlug[$ex->slug] = $row;
            }
            $examsByTitle[strtolower(trim((string) $ex->title))] = $row;
        }

        $wpQuizToLaravel = [];
        foreach (
            $this->pdo->query("SELECT ID, post_name, post_title FROM `{$p}posts` WHERE post_type='sfwd-quiz'")->fetchAll() as $q
        ) {
            $slug = (string) $q['post_name'];
            $titleKey = strtolower(trim(html_entity_decode((string) $q['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (isset($examsBySlug[$slug])) {
                $wpQuizToLaravel[(int) $q['ID']] = $examsBySlug[$slug];
            } elseif (isset($examsBySlug[$slug . '-' . $q['ID']])) {
                $wpQuizToLaravel[(int) $q['ID']] = $examsBySlug[$slug . '-' . $q['ID']];
            } elseif (isset($examsByTitle[$titleKey])) {
                $wpQuizToLaravel[(int) $q['ID']] = $examsByTitle[$titleKey];
            }
        }

        // Preload existing submissions keyed by exam_id:user_id:submitted_at
        $existingSub = [];
        foreach (DB::table('exam_submissions')->select('exam_id', 'user_id', 'submitted_at')->cursor() as $s) {
            $existingSub["{$s->exam_id}:{$s->user_id}:{$s->submitted_at}"] = true;
        }

        $hasMetaT = in_array("{$p}learndash_user_activity_meta", $tables, true);
        $hasAttemptType = Schema::hasColumn('exam_submissions', 'attempt_type');
        $hasCompletionSec = Schema::hasColumn('exam_submissions', 'completion_time_seconds');
        $hasVerification = Schema::hasColumn('exam_submissions', 'verification_status');

        $lastActId = 0;
        $chunkSize = 1500;
        $scanned = 0;
        $inserted = 0;
        $unmatched = 0;
        $now = now()->toDateTimeString();

        while (true) {
            $stmt = $this->pdo->prepare(
                "SELECT activity_id, user_id, post_id, activity_started, activity_completed, activity_updated
                 FROM `{$p}learndash_user_activity`
                 WHERE activity_id > ? AND activity_type = 'quiz' AND activity_status = 1
                 ORDER BY activity_id ASC
                 LIMIT {$chunkSize}"
            );
            $stmt->execute([$lastActId]);
            $rows = $stmt->fetchAll();
            if (empty($rows)) {
                break;
            }

            $actIds = array_map(static fn ($r) => (int) $r['activity_id'], $rows);
            $lastActId = end($actIds);

            $metaByAct = [];
            if ($hasMetaT && ! empty($actIds)) {
                $in = implode(',', $actIds);
                $mRows = $this->pdo->query(
                    "SELECT activity_id, activity_meta_key, activity_meta_value
                     FROM `{$p}learndash_user_activity_meta`
                     WHERE activity_id IN ({$in})
                       AND activity_meta_key IN ('score','count','points','total_points','timespent','percentage')"
                )->fetchAll();
                foreach ($mRows as $mr) {
                    $metaByAct[(int) $mr['activity_id']][(string) $mr['activity_meta_key']] = (string) ($mr['activity_meta_value'] ?? '');
                }
            }

            $batch = [];
            foreach ($rows as $r) {
                $scanned++;
                $aid = (int) $r['activity_id'];
                $laravelUid = $this->wpUserToLaravel[(int) $r['user_id']] ?? null;
                $examInfo = $wpQuizToLaravel[(int) $r['post_id']] ?? null;

                if (! $laravelUid || ! $examInfo) {
                    $unmatched++;
                    continue;
                }

                $examId = $examInfo['id'];
                $startTs = (int) ($r['activity_started'] ?: $r['activity_completed'] ?: $r['activity_updated'] ?: 0);
                $endTs = (int) ($r['activity_completed'] ?: $r['activity_updated'] ?: $startTs);
                $startedAt = $startTs > 946684800 ? date('Y-m-d H:i:s', $startTs) : $now;
                $submittedAt = $endTs > 946684800 ? date('Y-m-d H:i:s', $endTs) : $startedAt;

                $key = "{$examId}:{$laravelUid}:{$submittedAt}";
                if (isset($existingSub[$key])) {
                    continue;
                }
                $existingSub[$key] = true;

                $m = $metaByAct[$aid] ?? [];
                $totalQ = max(0, (int) ($m['count'] ?? 0));
                $correct = max(0, (int) ($m['score'] ?? 0));
                $wrong = max(0, $totalQ - $correct);
                $totalMarks = is_numeric($m['total_points'] ?? null) && (float) $m['total_points'] > 0
                    ? (float) $m['total_points']
                    : ($examInfo['total_marks'] > 0 ? $examInfo['total_marks'] : (float) $totalQ);
                $obtainedMarks = is_numeric($m['points'] ?? null)
                    ? (float) $m['points']
                    : (float) $correct;
                $timeSec = is_numeric($m['timespent'] ?? null)
                    ? max(1, (int) round((float) $m['timespent']))
                    : max(1, $endTs - $startTs);

                $rowInsert = [
                    'exam_id' => $examId,
                    'user_id' => $laravelUid,
                    'started_at' => $startedAt,
                    'submitted_at' => $submittedAt,
                    'total_marks' => $totalMarks,
                    'obtained_marks' => $obtainedMarks,
                    'total_questions' => $totalQ,
                    'total_answered' => $totalQ,
                    'total_skipped' => 0,
                    'total_correct' => $correct,
                    'total_wrong' => $wrong,
                    'negative_marks_deducted' => 0,
                    'status' => ExamSubmission::STATUS_EVALUATED,
                    'evaluated_at' => $submittedAt,
                    'evaluation_notes' => 'Migrated from thuhashop.com',
                    'created_at' => $startedAt,
                    'updated_at' => $submittedAt,
                ];
                if ($hasAttemptType) {
                    $rowInsert['attempt_type'] = ExamSubmission::ATTEMPT_PRACTICE;
                }
                if ($hasCompletionSec) {
                    $rowInsert['completion_time_seconds'] = $timeSec;
                }
                if ($hasVerification) {
                    $rowInsert['verification_status'] = ExamSubmission::VERIFICATION_VERIFIED;
                }

                $batch[] = $rowInsert;
            }

            if (! empty($batch)) {
                foreach (array_chunk($batch, 500) as $c) {
                    DB::table('exam_submissions')->insert($c);
                    $inserted += count($c);
                }
            }

            if ($this->sleepUs > 0) {
                usleep($this->sleepUs);
            }
        }

        return [
            'wp_quizzes_mapped' => count($wpQuizToLaravel),
            'scanned' => $scanned,
            'inserted' => $inserted,
            'unmatched' => $unmatched,
            'total_exam_submissions_now' => DB::table('exam_submissions')->count(),
        ];
    }

    /* =========================================================================
     * STEP 7: LESSON COMMENTS / Q&A (Read-only from wp_comments)
     * ========================================================================= */
    protected function runComments(): array
    {
        if (! Schema::hasTable('lesson_comments')) {
            return ['skipped' => 'lesson_comments table not present'];
        }

        $p = $this->prefix;
        $this->ensureUserMap();
        $this->ensureCourseAndBundleMaps();
        [$laravelLessonsByCourseSlug, $laravelLessonsByCourseTitle, $wpLessonMeta, $laravelLessonBySlugGlobal] = $this->buildWpLessonToLaravelMap();

        // Preload user email map as fallback for comments without WP user_id
        $userByEmail = [];
        foreach (DB::table('users')->select('id', 'email')->cursor() as $u) {
            if ($u->email) {
                $userByEmail[strtolower(trim((string) $u->email))] = (int) $u->id;
            }
        }

        // Preload existing comments signature to remain idempotent across reruns
        $existingSig = [];
        foreach (DB::table('lesson_comments')->select('lesson_id', 'user_id', 'created_at', 'content')->cursor() as $lc) {
            $existingSig["{$lc->lesson_id}:{$lc->user_id}:{$lc->created_at}:" . md5((string) $lc->content)] = true;
        }

        // Resolve WP lesson -> course_id via postmeta when needed
        $wpLessonCourseMap = [];
        foreach (
            $this->pdo->query("SELECT post_id, meta_value FROM `{$p}postmeta` WHERE meta_key = 'course_id'")->fetchAll() as $pm
        ) {
            $wpCid = (int) $pm['meta_value'];
            if (isset($this->wpCourseToLaravel[$wpCid])) {
                $wpLessonCourseMap[(int) $pm['post_id']] = $this->wpCourseToLaravel[$wpCid];
            }
        }

        $wpComments = $this->pdo->query(
            "SELECT c.comment_ID, c.comment_post_ID, c.user_id, c.comment_author_email, c.comment_date, c.comment_content, c.comment_parent
             FROM `{$p}comments` c
             INNER JOIN `{$p}posts` p ON p.ID = c.comment_post_ID
             WHERE c.comment_approved = '1'
               AND p.post_type IN ('sfwd-lessons', 'sfwd-topic')
             ORDER BY c.comment_parent ASC, c.comment_ID ASC"
        )->fetchAll();

        $wpCommentToLaravel = [];
        $inserted = 0;
        $skipped = 0;
        $now = now()->toDateTimeString();

        // Two passes: parent comments first, then replies (or multi-level replies)
        foreach ([false, true] as $repliesPass) {
            foreach ($wpComments as $wc) {
                $wpCommentId = (int) $wc['comment_ID'];
                $wpParentId = (int) $wc['comment_parent'];
                if ($repliesPass && $wpParentId === 0) {
                    continue;
                }
                if (! $repliesPass && $wpParentId > 0) {
                    continue;
                }

                $wpPostId = (int) $wc['comment_post_ID'];
                $lm = $wpLessonMeta[$wpPostId] ?? null;
                $laravelLessonId = null;
                if ($lm) {
                    $laravelCourseId = $wpLessonCourseMap[$wpPostId] ?? null;
                    if ($laravelCourseId) {
                        $laravelLessonId = $laravelLessonsByCourseSlug["{$laravelCourseId}:{$lm['slug']}"]
                            ?? $laravelLessonsByCourseTitle["{$laravelCourseId}:{$lm['title']}"]
                            ?? null;
                    }
                    if (! $laravelLessonId && $lm['slug'] !== '') {
                        $laravelLessonId = $laravelLessonBySlugGlobal[$lm['slug']] ?? null;
                    }
                }

                $wpUid = (int) $wc['user_id'];
                $email = strtolower(trim((string) ($wc['comment_author_email'] ?? '')));
                $laravelUserId = ($wpUid > 0 ? ($this->wpUserToLaravel[$wpUid] ?? null) : null)
                    ?? ($email !== '' ? ($userByEmail[$email] ?? null) : null);

                $content = trim(strip_tags(html_entity_decode((string) $wc['comment_content'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if (! $laravelLessonId || ! $laravelUserId || $content === '') {
                    $skipped++;
                    continue;
                }

                $dt = $this->sanitizeTs($wc['comment_date'] ?? null, $now);
                $sig = "{$laravelLessonId}:{$laravelUserId}:{$dt}:" . md5($content);
                if (isset($existingSig[$sig])) {
                    continue;
                }

                $parentId = $wpParentId > 0 ? ($wpCommentToLaravel[$wpParentId] ?? null) : null;
                $newId = DB::table('lesson_comments')->insertGetId([
                    'lesson_id' => $laravelLessonId,
                    'user_id' => $laravelUserId,
                    'parent_id' => $parentId,
                    'content' => $content,
                    'created_at' => $dt,
                    'updated_at' => $dt,
                ]);
                $wpCommentToLaravel[$wpCommentId] = $newId;
                $existingSig[$sig] = true;
                $inserted++;
            }
        }

        return [
            'wp_lesson_comments_found' => count($wpComments),
            'inserted' => $inserted,
            'skipped' => $skipped,
            'total_lesson_comments_now' => DB::table('lesson_comments')->count(),
        ];
    }

    /* =========================================================================
     * STEP 8: STATIC POLICY/INFO PAGES & TEACHER PROFILES
     * ========================================================================= */
    protected function runPagesAndTeachers(): array
    {
        $p = $this->prefix;
        $this->ensureUserMap();

        // A) Sync Terms & Conditions, Return/Refund, Privacy Policy, About, Contact, FAQ from WP pages
        $wpPages = $this->pdo->query(
            "SELECT ID, post_title, post_name, post_content
             FROM `{$p}posts`
             WHERE post_type = 'page' AND post_status = 'publish'
               AND (
                    LOWER(post_name) LIKE '%term%' OR LOWER(post_name) LIKE '%privacy%'
                 OR LOWER(post_name) LIKE '%refund%' OR LOWER(post_name) LIKE '%return%'
                 OR LOWER(post_name) LIKE '%about%' OR LOWER(post_name) LIKE '%contact%' OR LOWER(post_name) LIKE '%faq%'
                 OR LOWER(post_title) LIKE '%term%' OR LOWER(post_title) LIKE '%privacy%'
                 OR LOWER(post_title) LIKE '%refund%' OR LOWER(post_title) LIKE '%about%' OR LOWER(post_title) LIKE '%contact%'
               )"
        )->fetchAll();

        $pagesUpdated = [];
        $termsHtml = '';
        $refundHtml = '';
        $bestPrivacyHtml = '';
        $extraPages = [];

        foreach ($wpPages as $wp) {
            $slugL = strtolower((string) $wp['post_name']);
            $titleL = strtolower((string) $wp['post_title']);
            $cleanHtml = $this->cleanPolicyHtml((string) $wp['post_content']);
            if (mb_strlen(strip_tags($cleanHtml)) < 40) {
                continue;
            }
            if (str_contains($slugL, 'privacy') || str_contains($titleL, 'privacy')) {
                if (mb_strlen($cleanHtml) > mb_strlen($bestPrivacyHtml)) {
                    $bestPrivacyHtml = "<h2>" . e($this->rebrandText((string) $wp['post_title'])) . "</h2>\n" . $cleanHtml;
                }
            } elseif (str_contains($slugL, 'refund') || str_contains($slugL, 'return') || str_contains($titleL, 'refund') || str_contains($titleL, 'return')) {
                if (mb_strlen($cleanHtml) > mb_strlen($refundHtml)) {
                    $refundHtml = "<h2>" . e($this->rebrandText((string) $wp['post_title'])) . "</h2>\n" . $cleanHtml;
                }
            } elseif (str_contains($slugL, 'term') || str_contains($titleL, 'term')) {
                if (mb_strlen($cleanHtml) > mb_strlen($termsHtml)) {
                    $termsHtml = "<h2>" . e($this->rebrandText((string) $wp['post_title'])) . "</h2>\n" . $cleanHtml;
                }
            } elseif (str_contains($slugL, 'about') || str_contains($titleL, 'about')) {
                $extraPages['about-us'] = ['title' => 'About Us', 'html' => $cleanHtml];
            } elseif (str_contains($slugL, 'contact') || str_contains($titleL, 'contact')) {
                $extraPages['contact'] = ['title' => 'Contact Us', 'html' => $cleanHtml];
            } elseif (str_contains($slugL, 'faq') || str_contains($titleL, 'faq')) {
                $extraPages['faq'] = ['title' => 'Frequently Asked Questions', 'html' => $cleanHtml];
            }
        }

        if ($bestPrivacyHtml !== '') {
            $this->upsertPolicyPage('privacy-policy', 'Privacy Policy', $bestPrivacyHtml);
            $pagesUpdated[] = 'privacy-policy';
        }
        if ($termsHtml !== '') {
            $this->upsertPolicyPage('terms', 'Terms and Conditions', $termsHtml);
            $pagesUpdated[] = 'terms';
        }
        if ($refundHtml !== '') {
            $this->upsertPolicyPage('refund-policy', 'Return and Refund Policy', $refundHtml);
            $pagesUpdated[] = 'refund-policy';
        }
        foreach ($extraPages as $slug => $data) {
            $this->upsertPolicyPage($slug, $data['title'], $data['html'], false);
            $pagesUpdated[] = $slug;
        }

        // B) Teacher Profiles from WP course authors
        $authorIds = $this->pdo->query(
            "SELECT DISTINCT post_author FROM `{$p}posts` WHERE post_type='sfwd-courses' AND post_status='publish'"
        )->fetchAll(PDO::FETCH_COLUMN);

        $profilesCreated = 0;
        $order = 1;
        foreach ($authorIds as $rawAid) {
            $wpUid = (int) $rawAid;
            $laravelUid = $this->wpUserToLaravel[$wpUid] ?? null;
            if (! $laravelUid) {
                continue;
            }

            $u = DB::table('users')->where('id', $laravelUid)->first(['id', 'name']);
            if (! $u) {
                continue;
            }

            $bio = (string) ($this->pdo->query(
                "SELECT meta_value FROM `{$p}usermeta` WHERE user_id = {$wpUid} AND meta_key = 'description' LIMIT 1"
            )->fetchColumn() ?: '');

            $exists = TeacherProfile::where('user_id', $laravelUid)->exists();
            if (! $exists) {
                TeacherProfile::create([
                    'user_id' => $laravelUid,
                    'designation' => 'Senior Instructor & Mentor',
                    'institution' => 'EdGenie Medical & Varsity Wing',
                    'bio' => trim($this->rebrandText(strip_tags($bio))) ?: "{$u->name} — EdGenie-র অভিজ্ঞ একাডেমিক ও অ্যাডমিশন মেন্টর।",
                    'expertise' => 'Medical & Varsity Admission',
                    'is_featured' => true,
                    'order' => $order++,
                ]);
                $profilesCreated++;
            }
        }

        return [
            'wp_policy_pages_scanned' => count($wpPages),
            'pages_updated' => $pagesUpdated,
            'teacher_profiles_created' => $profilesCreated,
            'total_teacher_profiles_now' => DB::table('teacher_profiles')->count(),
        ];
    }

    /* =========================================================================
     * STEP 9: REWRITE & COPY INLINE WP MEDIA URLS LOCALLY (Courses, Lessons, Pages)
     * ========================================================================= */
    protected function runMediaRewrite(): array
    {
        $coursesUpdated = 0;
        $lessonsUpdated = 0;
        $pagesUpdated = 0;
        $filesCopied = 0;

        foreach (DB::table('courses')->where('description', 'like', '%thuhashop.com/wp-content/uploads/%')->select('id', 'description')->cursor() as $c) {
            [$rewritten, $copied] = $this->rewriteWpMediaUrlsInText((string) $c->description);
            $filesCopied += $copied;
            if ($rewritten !== (string) $c->description) {
                DB::table('courses')->where('id', $c->id)->update(['description' => $rewritten]);
                $coursesUpdated++;
            }
        }

        foreach (DB::table('lessons')->where('content', 'like', '%thuhashop.com/wp-content/uploads/%')->select('id', 'content')->cursor() as $l) {
            [$rewritten, $copied] = $this->rewriteWpMediaUrlsInText((string) $l->content);
            $filesCopied += $copied;
            if ($rewritten !== (string) $l->content) {
                DB::table('lessons')->where('id', $l->id)->update(['content' => $rewritten]);
                $lessonsUpdated++;
            }
        }

        foreach (Page::all() as $page) {
            $json = json_encode($page->blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (! is_string($json) || ! str_contains($json, 'thuhashop.com/wp-content/uploads/')) {
                continue;
            }
            [$rewrittenJson, $copied] = $this->rewriteWpMediaUrlsInText($json);
            $filesCopied += $copied;
            if ($rewrittenJson !== $json) {
                $decoded = json_decode($rewrittenJson, true);
                if (is_array($decoded)) {
                    $page->update(['blocks' => $decoded]);
                    $pagesUpdated++;
                }
            }
        }

        return [
            'courses_updated' => $coursesUpdated,
            'lessons_updated' => $lessonsUpdated,
            'pages_updated' => $pagesUpdated,
            'files_copied_locally' => $filesCopied,
        ];
    }

    protected function runSuccessStoryMedia(): array
    {
        $rels = [
            '2026/01/614948397_1193905102890057_7597575098728067428_n.jpg',
            '2026/01/613537609_1193905152890052_6601593178459891654_n.jpg',
            '2026/01/614532807_1193905099556724_6986124548256865007_n.jpg',
            '2026/01/612615150_1193905189556715_2335872542468934930_n.jpg',
            '2026/01/613150831_1193905162890051_8683833089673600858_n1.jpg',
            '2026/01/612535513_1193905196223381_7589993871173636954_n2.jpg',
            '2026/01/1.jpg',
            '2026/01/2.jpg',
            '2026/01/3.jpg',
            '2026/01/4.jpg',
            '2026/01/5.jpg',
            '2026/01/6.jpg',
            '2026/01/WhatsApp-Image-2026-01-16-at-1.19.52-AM.jpeg',
            '2026/01/10.jpeg',
            '2026/01/11.jpeg',
            '2026/01/12.jpeg',
            '2026/01/businessman-character-avatar-isolated_24877-60111.jpg',
        ];

        $copied = 0;
        $ready = 0;
        $missing = 0;
        foreach ($rels as $rel) {
            $wasCopied = false;
            $url = $this->copyWpUploadToLocal($rel, $wasCopied);
            if ($url !== null) {
                $ready++;
                if ($wasCopied) {
                    $copied++;
                }
            } else {
                $missing++;
            }
        }

        return ['copied' => $copied, 'ready' => $ready, 'missing' => $missing];
    }

    /* =========================================================================
     * STEP 10: COMPREHENSIVE MEDIA AUDIT & LOCAL COPY (ZERO EXTERNAL LINKS)
     * ========================================================================= */
    protected function runMediaAudit(): array
    {
        $pattern = '%thuhashop.com/wp-content/%';
        $anyUrlPattern = '%://%thuhashop.com%';

        $counts = [
            'courses_wp_content' => DB::table('courses')
                ->where('thumbnail', 'like', $pattern)
                ->orWhere('description', 'like', $pattern)
                ->orWhere('short_description', 'like', $pattern)
                ->count(),
            'bundles_wp_content' => DB::table('course_bundles')
                ->where('thumbnail', 'like', $pattern)
                ->orWhere('description', 'like', $pattern)
                ->orWhere('short_description', 'like', $pattern)
                ->count(),
            'lessons_wp_content' => DB::table('lessons')
                ->where('content', 'like', $pattern)
                ->orWhere('video_url', 'like', $pattern)
                ->count(),
            'lesson_attachments_wp_content' => DB::table('lesson_attachments')
                ->where('file_path', 'like', '%thuhashop.com%')
                ->count(),
            'exam_questions_wp_content' => DB::table('exam_questions')
                ->where('question_text', 'like', $pattern)
                ->orWhere('explanation', 'like', $pattern)
                ->orWhere('options', 'like', $pattern)
                ->orWhere('attachment_url', 'like', $pattern)
                ->count(),
            'pages_wp_content' => DB::table('pages')
                ->where('blocks', 'like', $pattern)
                ->count(),
            'teacher_profiles_wp_content' => DB::table('teacher_profiles')
                ->where('photo_url', 'like', $pattern)
                ->orWhere('bio', 'like', $pattern)
                ->count(),
            'website_settings_wp_content' => DB::table('website_settings')
                ->where('logo_url', 'like', $pattern)
                ->orWhere('favicon_url', 'like', $pattern)
                ->orWhere('header_settings', 'like', $pattern)
                ->orWhere('footer_settings', 'like', $pattern)
                ->count(),
            'courses_any_source_domain' => DB::table('courses')
                ->where('description', 'like', $anyUrlPattern)
                ->where('description', 'not like', '%main.thuhashop.com%')
                ->count(),
            'lessons_any_source_domain' => DB::table('lessons')
                ->where('content', 'like', $anyUrlPattern)
                ->where('content', 'not like', '%main.thuhashop.com%')
                ->count(),
            'courses_missing_thumb' => DB::table('courses')->whereNull('thumbnail')->orWhere('thumbnail', '')->count(),
            'bundles_missing_thumb' => DB::table('course_bundles')->whereNull('thumbnail')->orWhere('thumbnail', '')->count(),
        ];

        return $counts;
    }

    protected function runSyncAllMedia(): array
    {
        $this->ensureUserMap();
        $this->ensureCourseAndBundleMaps();
        $p = $this->prefix;

        $stats = [
            'course_thumbs_filled' => 0,
            'bundle_thumbs_filled' => 0,
            'teacher_photos_filled' => 0,
            'attachments_localized' => 0,
            'files_copied' => 0,
            'rows_rewritten' => 0,
            'missing_files_on_disk' => 0,
        ];

        // 1. Copy missing thumbnails directly from WP sfwd-courses, groups, and linked WooCommerce products
        $wpPostIdsForThumbs = array_unique(array_merge(array_keys($this->wpCourseToLaravel), array_keys($this->wpBundleToLaravel)));
        if (! empty($wpPostIdsForThumbs)) {
            $inCsv = implode(',', array_map('intval', $wpPostIdsForThumbs));
            $thumbMeta = $this->pdo->query(
                "SELECT post_id, meta_value FROM `{$p}postmeta` WHERE post_id IN ({$inCsv}) AND meta_key = '_thumbnail_id'"
            )->fetchAll();

            $directThumbIds = [];
            foreach ($thumbMeta as $tm) {
                if (ctype_digit((string) $tm['meta_value'])) {
                    $directThumbIds[(int) $tm['post_id']] = (int) $tm['meta_value'];
                }
            }

            // Also check all WooCommerce products linked via _related_course or _related_group
            $prodRows = $this->pdo->query(
                "SELECT pm.post_id, pm.meta_key, pm.meta_value
                 FROM `{$p}postmeta` pm
                 INNER JOIN `{$p}posts` p ON p.ID = pm.post_id
                 WHERE p.post_type = 'product' AND pm.meta_key IN ('_related_course','_related_group','_thumbnail_id')"
            )->fetchAll();
            $prodMeta = [];
            foreach ($prodRows as $pr) {
                $prodMeta[(int) $pr['post_id']][(string) $pr['meta_key']] = (string) $pr['meta_value'];
            }
            foreach ($prodMeta as $pm) {
                $tid = isset($pm['_thumbnail_id']) && ctype_digit($pm['_thumbnail_id']) ? (int) $pm['_thumbnail_id'] : 0;
                if (! $tid) {
                    continue;
                }
                if (! empty($pm['_related_course'])) {
                    $rc = @unserialize($pm['_related_course'], ['allowed_classes' => false]);
                    $ids = is_array($rc) ? array_map('intval', $rc) : (is_numeric($pm['_related_course']) ? [(int) $pm['_related_course']] : []);
                    foreach ($ids as $wcid) {
                        if (! isset($directThumbIds[$wcid])) {
                            $directThumbIds[$wcid] = $tid;
                        }
                    }
                }
                if (! empty($pm['_related_group'])) {
                    $rg = @unserialize($pm['_related_group'], ['allowed_classes' => false]);
                    $ids = is_array($rg) ? array_map('intval', $rg) : (is_numeric($pm['_related_group']) ? [(int) $pm['_related_group']] : []);
                    foreach ($ids as $wgid) {
                        if (! isset($directThumbIds[$wgid])) {
                            $directThumbIds[$wgid] = $tid;
                        }
                    }
                }
            }

            $allAttIds = array_values(array_unique(array_values($directThumbIds)));
            if (! empty($allAttIds)) {
                $attCsv = implode(',', $allAttIds);
                $attFiles = [];
                foreach (
                    $this->pdo->query("SELECT post_id, meta_value FROM `{$p}postmeta` WHERE post_id IN ({$attCsv}) AND meta_key = '_wp_attached_file'")->fetchAll() as $af
                ) {
                    $attFiles[(int) $af['post_id']] = trim((string) $af['meta_value']);
                }

                foreach ($this->wpCourseToLaravel as $wpCid => $lCid) {
                    $tid = $directThumbIds[$wpCid] ?? null;
                    $rel = $tid ? ($attFiles[$tid] ?? null) : null;
                    if (! $rel) {
                        continue;
                    }
                    $cur = DB::table('courses')->where('id', $lCid)->value('thumbnail');
                    if (empty($cur) || str_contains((string) $cur, 'thuhashop.com')) {
                        $wasCopied = false;
                        $localUrl = $this->copyWpUploadToLocal($rel, $wasCopied);
                        if ($localUrl) {
                            DB::table('courses')->where('id', $lCid)->update(['thumbnail' => $localUrl]);
                            $stats['course_thumbs_filled']++;
                            if ($wasCopied) {
                                $stats['files_copied']++;
                            }
                        }
                    }
                }

                foreach ($this->wpBundleToLaravel as $wpBid => $lBid) {
                    $tid = $directThumbIds[$wpBid] ?? null;
                    $rel = $tid ? ($attFiles[$tid] ?? null) : null;
                    if (! $rel) {
                        continue;
                    }
                    $cur = DB::table('course_bundles')->where('id', $lBid)->value('thumbnail');
                    if (empty($cur) || str_contains((string) $cur, 'thuhashop.com')) {
                        $wasCopied = false;
                        $localUrl = $this->copyWpUploadToLocal($rel, $wasCopied);
                        if ($localUrl) {
                            DB::table('course_bundles')->where('id', $lBid)->update(['thumbnail' => $localUrl]);
                            $stats['bundle_thumbs_filled']++;
                            if ($wasCopied) {
                                $stats['files_copied']++;
                            }
                        }
                    }
                }
            }
        }

        // 2. Teacher profile avatars from WP usermeta
        $wpByLaravelUid = array_flip($this->wpUserToLaravel);
        foreach (TeacherProfile::all() as $tp) {
            $rawPhoto = $tp->getRawOriginal('photo_url');
            if ($rawPhoto && str_contains($rawPhoto, 'thuhashop.com/wp-content/uploads/')) {
                [$rewritten, $c] = $this->rewriteWpMediaUrlsInText($rawPhoto);
                $stats['files_copied'] += $c;
                if ($rewritten !== $rawPhoto) {
                    DB::table('teacher_profiles')->where('id', $tp->id)->update(['photo_url' => $rewritten]);
                    $stats['teacher_photos_filled']++;
                }
                continue;
            }
            if (! empty($rawPhoto)) {
                continue;
            }
            $wpUid = $wpByLaravelUid[$tp->user_id] ?? null;
            if (! $wpUid) {
                continue;
            }
            $avRows = $this->pdo->query(
                "SELECT meta_key, meta_value FROM `{$p}usermeta`
                 WHERE user_id = {$wpUid}
                   AND meta_key IN ('{$p}user_avatar','wp_user_avatar','simple_local_avatar','_tutor_profile_photo')"
            )->fetchAll();
            foreach ($avRows as $av) {
                $val = trim((string) $av['meta_value']);
                $attId = 0;
                if (ctype_digit($val)) {
                    $attId = (int) $val;
                } else {
                    $un = @unserialize($val, ['allowed_classes' => false]);
                    if (is_array($un)) {
                        $attId = (int) ($un['media_id'] ?? $un['id'] ?? 0);
                        if (! $attId && ! empty($un['full']) && str_contains((string) $un['full'], 'wp-content/uploads/')) {
                            [$rewritten, $c] = $this->rewriteWpMediaUrlsInText((string) $un['full']);
                            $stats['files_copied'] += $c;
                            if (str_starts_with($rewritten, '/storage/')) {
                                DB::table('teacher_profiles')->where('id', $tp->id)->update(['photo_url' => $rewritten]);
                                $stats['teacher_photos_filled']++;
                                break;
                            }
                        }
                    }
                }
                if ($attId > 0) {
                    $rel = $this->pdo->query("SELECT meta_value FROM `{$p}postmeta` WHERE post_id = {$attId} AND meta_key = '_wp_attached_file' LIMIT 1")->fetchColumn();
                    if ($rel) {
                        $wasCopied = false;
                        $localUrl = $this->copyWpUploadToLocal(trim((string) $rel), $wasCopied);
                        if ($localUrl) {
                            DB::table('teacher_profiles')->where('id', $tp->id)->update(['photo_url' => $localUrl]);
                            $stats['teacher_photos_filled']++;
                            if ($wasCopied) {
                                $stats['files_copied']++;
                            }
                            break;
                        }
                    }
                }
            }
        }

        // 3. Lesson attachments (PDFs, notes, images hosted on thuhashop.com -> private local storage)
        foreach (DB::table('lesson_attachments')->where('file_path', 'like', '%thuhashop.com%')->cursor() as $att) {
            $rawPath = (string) $att->file_path;
            if (preg_match('#https?://(?:www\.)?thuhashop\.com/wp-content/uploads/([^\s"\'<>\\\\)]+)#i', $rawPath, $m)) {
                $rawRel = preg_replace('/[?#].*$/', '', $m[1]) ?? $m[1];
                $relPath = ltrim(rawurldecode($rawRel), '/');
                $privateRel = $this->copyWpUploadToPrivateAttachment($relPath, $wasCopied, $fileSize);
                if ($privateRel) {
                    if ($wasCopied) {
                        $stats['files_copied']++;
                    }
                    DB::table('lesson_attachments')->where('id', $att->id)->update([
                        'file_path' => $privateRel,
                        'is_private' => true,
                        'file_size' => $fileSize > 0 ? $fileSize : $att->file_size,
                    ]);
                    $stats['attachments_localized']++;
                } else {
                    $stats['missing_files_on_disk']++;
                }
            }
        }

        // 4. Rewrite all remaining thuhashop.com/wp-content/uploads URLs across every text/HTML/JSON column
        $textColumns = [
            ['table' => 'courses', 'cols' => ['thumbnail', 'short_description', 'description', 'action_buttons', 'enrolled_action_buttons', 'how_to_buy_url']],
            ['table' => 'course_bundles', 'cols' => ['thumbnail', 'short_description', 'description']],
            ['table' => 'lessons', 'cols' => ['content', 'video_url']],
            ['table' => 'exams', 'cols' => ['description']],
            ['table' => 'exam_questions', 'cols' => ['question_text', 'explanation', 'options', 'attachment_url']],
            ['table' => 'teacher_profiles', 'cols' => ['photo_url', 'bio']],
            ['table' => 'media', 'cols' => ['url']],
            ['table' => 'course_routines', 'cols' => ['description', 'link_url', 'meta']],
            ['table' => 'live_classes', 'cols' => ['description', 'live_url']],
        ];

        foreach ($textColumns as $spec) {
            $table = $spec['table'];
            if (! Schema::hasTable($table)) {
                continue;
            }
            $validCols = array_values(array_filter($spec['cols'], static fn ($c) => Schema::hasColumn($table, $c)));
            if (empty($validCols)) {
                continue;
            }
            $query = DB::table($table)->select(array_merge(['id'], $validCols));
            $query->where(function ($q) use ($validCols) {
                foreach ($validCols as $idx => $col) {
                    $method = $idx === 0 ? 'where' : 'orWhere';
                    $q->{$method}($col, 'like', '%thuhashop.com/wp-content/%');
                }
            });

            foreach ($query->cursor() as $row) {
                $updates = [];
                foreach ($validCols as $col) {
                    $val = $row->{$col};
                    if (! is_string($val) || $val === '' || ! str_contains($val, 'thuhashop.com/wp-content/')) {
                        continue;
                    }
                    // Handle JSON-escaped slashes if present
                    $unescaped = str_contains($val, '\/') ? str_replace('\/', '/', $val) : $val;
                    [$rewritten, $c] = $this->rewriteWpMediaUrlsInText($unescaped);
                    $stats['files_copied'] += $c;
                    // Strip any remaining WP srcset pointing to missing resized images on thuhashop.com
                    $rewritten = preg_replace('/\s+srcset="[^"]*thuhashop\.com\/wp-content\/[^"]*"/i', '', $rewritten) ?? $rewritten;
                    if (str_contains($val, '\/') && ! str_contains($val, '<')) {
                        $decoded = json_decode($rewritten, true);
                        if (is_array($decoded)) {
                            $rewritten = json_encode($decoded, JSON_UNESCAPED_UNICODE);
                        }
                    }
                    if ($rewritten !== $val) {
                        $updates[$col] = $rewritten;
                    }
                }
                if (! empty($updates)) {
                    DB::table($table)->where('id', $row->id)->update($updates);
                    $stats['rows_rewritten']++;
                }
            }
        }

        // 5. Pages & WebsiteSetting
        foreach (Page::all() as $page) {
            $json = json_encode($page->blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($json) && str_contains($json, 'thuhashop.com/wp-content/')) {
                [$rewrittenJson, $c] = $this->rewriteWpMediaUrlsInText($json);
                $stats['files_copied'] += $c;
                if ($rewrittenJson !== $json) {
                    $decoded = json_decode($rewrittenJson, true);
                    if (is_array($decoded)) {
                        $page->update(['blocks' => $decoded]);
                        $stats['rows_rewritten']++;
                    }
                }
            }
        }

        $ws = \App\Models\WebsiteSetting::first();
        if ($ws) {
            $wsUpdates = [];
            foreach (['logo_url', 'favicon_url'] as $col) {
                $v = $ws->{$col};
                if (is_string($v) && str_contains($v, 'thuhashop.com/wp-content/')) {
                    [$rewritten, $c] = $this->rewriteWpMediaUrlsInText($v);
                    $stats['files_copied'] += $c;
                    if ($rewritten !== $v) {
                        $wsUpdates[$col] = $rewritten;
                    }
                }
            }
            foreach (['header_settings', 'footer_settings'] as $jCol) {
                $json = json_encode($ws->{$jCol}, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($json) && str_contains($json, 'thuhashop.com/wp-content/')) {
                    [$rewrittenJson, $c] = $this->rewriteWpMediaUrlsInText($json);
                    $stats['files_copied'] += $c;
                    if ($rewrittenJson !== $json) {
                        $decoded = json_decode($rewrittenJson, true);
                        if (is_array($decoded)) {
                            $wsUpdates[$jCol] = $decoded;
                        }
                    }
                }
            }
            if (! empty($wsUpdates)) {
                $ws->update($wsUpdates);
                $stats['rows_rewritten']++;
            }
        }

        \Illuminate\Support\Facades\Cache::increment('public_courses_cache_version');
        \Illuminate\Support\Facades\Cache::forget('website_setting_current_v1');

        $stats['audit_after'] = $this->runMediaAudit();
        return $stats;
    }

    protected function runImportAllMedia(): array
    {
        $p = $this->prefix;
        $adminId = User::where('role', User::ROLE_ADMIN)->value('id') ?? 1;

        $stats = [
            'wp_attachments_scanned' => 0,
            'wp_files_copied' => 0,
            'wp_files_already_local' => 0,
            'wp_files_missing_on_disk' => 0,
            'media_records_inserted' => 0,
            'exam_questions_fixed' => 0,
        ];

        // 1. Copy every WordPress attachment post (_wp_attached_file) read-only into storage/app/public/wp-media/
        $lastId = 0;
        $chunkSize = 500;
        while (true) {
            $rows = $this->pdo->prepare(
                "SELECT p.ID, p.post_title, p.post_mime_type, pm.meta_value AS attached_file
                 FROM `{$p}posts` p
                 INNER JOIN `{$p}postmeta` pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
                 WHERE p.post_type = 'attachment' AND p.ID > ?
                 ORDER BY p.ID ASC
                 LIMIT {$chunkSize}"
            );
            $rows->execute([$lastId]);
            $batch = $rows->fetchAll();
            if (empty($batch)) {
                break;
            }

            foreach ($batch as $r) {
                $lastId = (int) $r['ID'];
                $stats['wp_attachments_scanned']++;
                $rel = ltrim(trim((string) ($r['attached_file'] ?? '')), '/');
                if ($rel === '' || str_contains($rel, '..')) {
                    continue;
                }
                // Skip Elementor generated CSS/font artifacts
                if (str_starts_with($rel, 'elementor/') || str_starts_with($rel, 'wp-rocket/')) {
                    continue;
                }

                $wasCopied = false;
                $localUrl = $this->copyWpUploadToLocal($rel, $wasCopied);
                if ($localUrl !== null) {
                    if ($wasCopied) {
                        $stats['wp_files_copied']++;
                    } else {
                        $stats['wp_files_already_local']++;
                    }
                } else {
                    $stats['wp_files_missing_on_disk']++;
                }
            }

            if ($this->sleepUs > 0) {
                usleep($this->sleepUs);
            }
        }

        // 2. Also fix any relative /wp-content/uploads/... links inside exam_questions
        foreach (
            DB::table('exam_questions')
                ->where('question_text', 'like', '%/wp-content/uploads/%')
                ->orWhere('explanation', 'like', '%/wp-content/uploads/%')
                ->orWhere('options', 'like', '%/wp-content/uploads/%')
                ->orWhere('attachment_url', 'like', '%/wp-content/uploads/%')
                ->select('id', 'question_text', 'explanation', 'options', 'attachment_url')
                ->cursor() as $eq
        ) {
            $updates = [];
            foreach (['question_text', 'explanation', 'options', 'attachment_url'] as $col) {
                $val = $eq->{$col};
                if (! is_string($val) || $val === '' || ! str_contains($val, '/wp-content/uploads/')) {
                    continue;
                }
                $unescaped = str_contains($val, '\/') ? str_replace('\/', '/', $val) : $val;
                $rewritten = preg_replace_callback(
                    '#(?:https?://(?:www\.)?thuhashop\.com)?/wp-content/uploads/([^\s"\'<>\\\\)]+)#i',
                    function (array $m) use (&$stats): string {
                        $rawRel = preg_replace('/[?#].*$/', '', $m[1]) ?? $m[1];
                        $relRaw = ltrim(rawurldecode($rawRel), '/');
                        if ($relRaw === '' || str_contains($relRaw, '..')) {
                            return $m[0];
                        }
                        $wasCopied = false;
                        $local = $this->copyWpUploadToLocal($relRaw, $wasCopied);
                        if ($wasCopied) {
                            $stats['wp_files_copied']++;
                        }
                        return $local ?? $m[0];
                    },
                    $unescaped
                ) ?? $unescaped;
                $rewritten = preg_replace('/\s+srcset="[^"]*\/wp-content\/[^"]*"/i', '', $rewritten) ?? $rewritten;
                if (str_contains($val, '\/') && ! str_contains($val, '<')) {
                    $dec = json_decode($rewritten, true);
                    if (is_array($dec)) {
                        $rewritten = json_encode($dec, JSON_UNESCAPED_UNICODE);
                    }
                }
                if ($rewritten !== $val) {
                    $updates[$col] = $rewritten;
                }
            }
            if (! empty($updates)) {
                DB::table('exam_questions')->where('id', $eq->id)->update($updates);
                $stats['exam_questions_fixed']++;
            }
        }

        // 3. Register all local media files into `media` table so Media Library & Exam MediaPickerModal show everything
        $existingPaths = [];
        foreach (DB::table('media')->select('file_path')->cursor() as $m) {
            $existingPaths[(string) $m->file_path] = true;
        }

        $folders = ['wp-media', 'exam-media', 'course-media', 'home-media', 'exam-attachments'];
        $imageExts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif', 'bmp', 'ico'];
        $docExts = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip'];
        $videoExts = ['mp4', 'webm', 'ogg', 'mov', 'avi', 'mkv'];
        $audioExts = ['mp3', 'wav', 'ogg', 'm4a', 'aac'];

        $insertBatch = [];
        $now = now()->toDateTimeString();

        foreach ($folders as $folder) {
            $baseDir = storage_path('app/public/' . $folder);
            if (! is_dir($baseDir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($baseDir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $fileInfo) {
                /** @var \SplFileInfo $fileInfo */
                if (! $fileInfo->isFile()) {
                    continue;
                }
                $absPath = $fileInfo->getPathname();
                $relInsideFolder = ltrim(str_replace('\\', '/', substr($absPath, strlen($baseDir))), '/');
                $filePath = $folder . '/' . $relInsideFolder;
                if (isset($existingPaths[$filePath])) {
                    continue;
                }

                $ext = strtolower($fileInfo->getExtension());
                if (in_array($ext, ['php', 'html', 'htm', 'js', 'css', 'woff', 'woff2', 'ttf'], true)) {
                    continue;
                }

                $fileType = 'other';
                if (in_array($ext, $imageExts, true)) {
                    $fileType = 'image';
                } elseif (in_array($ext, $docExts, true)) {
                    $fileType = 'document';
                } elseif (in_array($ext, $videoExts, true)) {
                    $fileType = 'video';
                } elseif (in_array($ext, $audioExts, true)) {
                    $fileType = 'audio';
                }

                $mime = match ($ext) {
                    'jpg', 'jpeg' => 'image/jpeg',
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                    'gif' => 'image/gif',
                    'pdf' => 'application/pdf',
                    'mp4' => 'video/mp4',
                    'mp3' => 'audio/mpeg',
                    default => 'application/octet-stream',
                };

                $encoded = implode('/', array_map('rawurlencode', explode('/', $filePath)));
                $insertBatch[] = [
                    'user_id' => $adminId,
                    'file_name' => mb_substr($fileInfo->getFilename(), 0, 500),
                    'file_path' => mb_substr($filePath, 0, 500),
                    'file_type' => $fileType,
                    'mime_type' => mb_substr($mime, 0, 100),
                    'file_size' => (int) $fileInfo->getSize(),
                    'url' => '/storage/' . $encoded,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $existingPaths[$filePath] = true;

                if (count($insertBatch) >= 250) {
                    DB::table('media')->insert($insertBatch);
                    $stats['media_records_inserted'] += count($insertBatch);
                    $insertBatch = [];
                }
            }
        }

        if (! empty($insertBatch)) {
            DB::table('media')->insert($insertBatch);
            $stats['media_records_inserted'] += count($insertBatch);
        }

        $stats['total_media_library_now'] = DB::table('media')->count();
        return $stats;
    }

    /**
     * Deep-verify EVERY table (including JSON-escaped strings like exam_questions.options),
     * auto-fix any remaining wp-content/thuhashop.com URLs, and check local storage files on disk.
     */
    protected function runDeepMediaVerify(): array
    {
        $stats = [
            'wp_urls_auto_fixed_rows' => 0,
            'wp_files_copied_now' => 0,
            'wp_missing_on_source_disk' => [],
            'remaining_old_domain_hits' => [],
            'remaining_wp_content_hits' => [],
            'exam_questions_total' => 0,
            'exam_questions_with_media' => 0,
            'exam_options_with_media' => 0,
            'exam_questions_external_img_urls' => [],
            'local_storage_refs_checked' => 0,
            'local_storage_missing_on_disk' => [],
        ];

        $rewriteAnyWpUrl = function (string $text) use (&$stats): string {
            $hadEscaped = str_contains($text, '\\/');
            $working = $hadEscaped ? str_replace('\\/', '/', $text) : $text;

            $working = preg_replace_callback(
                '#(?:https?://(?:www\.)?thuhashop\.com)?/wp-content/uploads/([^\s"\'<>\\\\)]+)#i',
                function (array $m) use (&$stats): string {
                    $rawRel = preg_replace('/[?#].*$/', '', $m[1]) ?? $m[1];
                    $relRaw = ltrim(rawurldecode($rawRel), '/');
                    if ($relRaw === '' || str_contains($relRaw, '..')) {
                        return $m[0];
                    }
                    $wasCopied = false;
                    $local = $this->copyWpUploadToLocal($relRaw, $wasCopied);
                    if ($local !== null) {
                        if ($wasCopied) {
                            $stats['wp_files_copied_now']++;
                        }
                        return $local;
                    }
                    if (count($stats['wp_missing_on_source_disk']) < 15) {
                        $stats['wp_missing_on_source_disk'][] = $relRaw;
                    }
                    return $m[0];
                },
                $working
            ) ?? $working;

            // Strip srcset pointing to old thuhashop.com/wp-content
            $working = preg_replace('/\s+srcset="[^"]*\/wp-content\/[^"]*"/i', '', $working) ?? $working;

            if ($hadEscaped && ! str_contains($text, '<')) {
                $decoded = json_decode($working, true);
                if (is_array($decoded)) {
                    return json_encode($decoded, JSON_UNESCAPED_UNICODE) ?: $working;
                }
            }

            return $working;
        };

        // 1. Check lesson_attachments (including escaped slashes)
        if (Schema::hasTable('lesson_attachments')) {
            foreach (DB::table('lesson_attachments')->select('id', 'file_path', 'file_size')->cursor() as $att) {
                $fp = (string) ($att->file_path ?? '');
                $unesc = str_replace('\\/', '/', $fp);
                if (preg_match('#(?:https?://(?:www\.)?thuhashop\.com)?/wp-content/uploads/([^\s"\'<>\\\\)]+)#i', $unesc, $m)) {
                    $rawRel = preg_replace('/[?#].*$/', '', $m[1]) ?? $m[1];
                    $relPath = ltrim(rawurldecode($rawRel), '/');
                    $wasCopied = false;
                    $fileSize = 0;
                    $privateRel = $this->copyWpUploadToPrivateAttachment($relPath, $wasCopied, $fileSize);
                    if ($privateRel) {
                        if ($wasCopied) {
                            $stats['wp_files_copied_now']++;
                        }
                        DB::table('lesson_attachments')->where('id', $att->id)->update([
                            'file_path' => $privateRel,
                            'is_private' => true,
                            'file_size' => $fileSize > 0 ? $fileSize : $att->file_size,
                        ]);
                        $stats['wp_urls_auto_fixed_rows']++;
                    }
                }
            }
        }

        // 2. Auto-fix & audit every text/HTML/JSON column across all tables
        $specs = [
            'exam_questions' => ['question_text', 'explanation', 'options', 'attachment_url'],
            'exams' => ['description'],
            'courses' => ['thumbnail', 'short_description', 'description', 'action_buttons', 'enrolled_action_buttons', 'how_to_buy_url'],
            'course_bundles' => ['thumbnail', 'short_description', 'description'],
            'lessons' => ['content', 'video_url'],
            'pages' => ['blocks'],
            'website_settings' => ['logo_url', 'favicon_url', 'header_settings', 'footer_settings'],
            'teacher_profiles' => ['photo_url', 'bio'],
            'course_routines' => ['description', 'link_url', 'meta'],
            'live_classes' => ['description', 'live_url'],
            'categories' => ['image', 'thumbnail', 'icon', 'description'],
            'notifications' => ['data'],
            'media' => ['url'],
        ];

        $checkLocalStorageFile = function (string $storageUrl) use (&$stats): void {
            $decodedPath = rawurldecode(preg_replace('/[?#].*$/', '', $storageUrl) ?? $storageUrl);
            if (! str_starts_with($decodedPath, '/storage/')) {
                return;
            }
            $rel = ltrim(substr($decodedPath, strlen('/storage/')), '/');
            if ($rel === '' || str_contains($rel, '..')) {
                return;
            }
            $stats['local_storage_refs_checked']++;
            $abs = storage_path('app/public/' . $rel);
            if (! is_file($abs) && count($stats['local_storage_missing_on_disk']) < 20) {
                $stats['local_storage_missing_on_disk'][] = $decodedPath;
            }
        };

        foreach ($specs as $table => $cols) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $validCols = array_values(array_filter($cols, static fn ($c) => Schema::hasColumn($table, $c)));
            if (empty($validCols)) {
                continue;
            }

            foreach (DB::table($table)->select(array_merge(['id'], $validCols))->cursor() as $row) {
                $updates = [];
                foreach ($validCols as $col) {
                    $val = $row->{$col};
                    if (! is_string($val) || $val === '') {
                        continue;
                    }
                    $unesc = str_replace('\\/', '/', $val);

                    // Fix any wp-content/uploads URL (full or relative, raw or JSON-escaped)
                    if (stripos($unesc, '/wp-content/uploads/') !== false) {
                        $fixed = $rewriteAnyWpUrl($val);
                        if ($fixed !== $val) {
                            $updates[$col] = $fixed;
                            $val = $fixed;
                            $unesc = str_replace('\\/', '/', $val);
                        }
                    }

                    // Audit old domain (exclude main.thuhashop.com)
                    $withoutMain = str_ireplace('main.thuhashop.com', '', $unesc);
                    if (stripos($withoutMain, 'thuhashop.com') !== false) {
                        $key = "{$table}.{$col}";
                        $stats['remaining_old_domain_hits'][$key] = ($stats['remaining_old_domain_hits'][$key] ?? 0) + 1;
                    }

                    // Audit any remaining wp-content reference
                    if (stripos($unesc, 'wp-content/') !== false) {
                        $key = "{$table}.{$col}";
                        $stats['remaining_wp_content_hits'][$key] = ($stats['remaining_wp_content_hits'][$key] ?? 0) + 1;
                    }

                    // Track exam_questions stats & external image links
                    if ($table === 'exam_questions') {
                        if ($col === 'options' && (stripos($unesc, '<img') !== false || stripos($unesc, '/storage/') !== false || preg_match('#https?://#i', $unesc))) {
                            $stats['exam_options_with_media']++;
                        }
                        if (preg_match_all('#/storage/[^\s"\'<>\\\\)]+#', $unesc, $sm)) {
                            foreach ($sm[0] as $sp) {
                                $checkLocalStorageFile($sp);
                            }
                        }
                        if (preg_match_all('#src=["\'](https?://[^"\']+)["\']#i', $unesc, $em)) {
                            foreach ($em[1] as $extUrl) {
                                if (! str_contains($extUrl, 'main.thuhashop.com')) {
                                    if (count($stats['exam_questions_external_img_urls']) < 20) {
                                        $stats['exam_questions_external_img_urls'][] = [
                                            'id' => $row->id,
                                            'col' => $col,
                                            'url' => $extUrl,
                                        ];
                                    }
                                }
                            }
                        }
                    } elseif (in_array($col, ['thumbnail', 'photo_url', 'logo_url', 'favicon_url'], true) && str_starts_with($unesc, '/storage/')) {
                        $checkLocalStorageFile($unesc);
                    }
                }

                if ($table === 'exam_questions') {
                    $stats['exam_questions_total']++;
                    $joined = str_replace('\\/', '/', ($row->question_text ?? '') . ' ' . ($row->explanation ?? '') . ' ' . ($row->options ?? '') . ' ' . ($row->attachment_url ?? ''));
                    if (stripos($joined, '<img') !== false || stripos($joined, '/storage/') !== false) {
                        $stats['exam_questions_with_media']++;
                    }
                }

                if (! empty($updates)) {
                    DB::table($table)->where('id', $row->id)->update($updates);
                    $stats['wp_urls_auto_fixed_rows']++;
                }
            }
        }

        if ($stats['wp_urls_auto_fixed_rows'] > 0) {
            \Illuminate\Support\Facades\Cache::increment('public_courses_cache_version');
            \Illuminate\Support\Facades\Cache::forget('website_setting_current_v1');
        }

        return $stats;
    }

    /**
     * Strictly read-only inspection of WooCommerce SSLCommerz settings on thuhashop.com.
     */
    protected function runInspectSslcommerz(): array
    {
        $p = $this->prefix;
        $rows = $this->pdo->query(
            "SELECT option_name, option_value
             FROM `{$p}options`
             WHERE option_name LIKE '%ssl%'
                OR option_name LIKE 'woocommerce_%_settings'"
        )->fetchAll();

        $sslOptions = [];
        $gatewayOptionNames = [];
        foreach ($rows as $row) {
            $name = (string) $row['option_name'];
            $gatewayOptionNames[] = $name;
            if (stripos($name, 'ssl') !== false) {
                $raw = (string) ($row['option_value'] ?? '');
                $decoded = @unserialize($raw, ['allowed_classes' => false]);
                $sslOptions[$name] = is_array($decoded) ? $decoded : $raw;
            }
        }

        $activePluginsRaw = (string) ($this->pdo->query(
            "SELECT option_value FROM `{$p}options` WHERE option_name = 'active_plugins' LIMIT 1"
        )->fetchColumn() ?: '');
        $activePlugins = @unserialize($activePluginsRaw, ['allowed_classes' => false]);
        $sslPlugins = is_array($activePlugins)
            ? array_values(array_filter($activePlugins, static fn ($pl) => stripos((string) $pl, 'ssl') !== false || stripos((string) $pl, 'payment') !== false))
            : [];

        return [
            'gateway_option_names' => $gatewayOptionNames,
            'ssl_options' => $sslOptions,
            'matching_plugins' => $sslPlugins,
        ];
    }

    /**
     * Strictly read-only import of SSLCommerz configuration from thuhashop.com into WebsiteSetting.
     */
    protected function runImportSslcommerz(): array
    {
        $p = $this->prefix;
        $raw = (string) ($this->pdo->query(
            "SELECT option_value FROM `{$p}options` WHERE option_name = 'woocommerce_sslcommerz_settings' LIMIT 1"
        )->fetchColumn() ?: '');

        $wp = @unserialize($raw, ['allowed_classes' => false]);
        if (! is_array($wp) || empty($wp['store_id']) || empty($wp['store_password'])) {
            return ['imported' => false, 'reason' => 'woocommerce_sslcommerz_settings not found or incomplete on source WP'];
        }

        $isLive = strtolower((string) ($wp['testmode'] ?? 'no')) !== 'yes';
        $enabled = strtolower((string) ($wp['enabled'] ?? 'yes')) === 'yes';

        $setting = \App\Models\WebsiteSetting::current();
        $defaults = \App\Models\WebsiteSetting::defaultSslcommerzSettings();
        $current = is_array($setting->sslcommerz_settings) ? $setting->sslcommerz_settings : [];

        $merged = array_merge($defaults, $current, [
            'enabled' => $enabled,
            'environment' => $isLive ? 'live' : 'sandbox',
            'display_name' => 'Pay Online',
            'description' => trim((string) ($wp['description'] ?? $defaults['description'])) ?: $defaults['description'],
        ]);

        if ($isLive) {
            $merged['live_store_id'] = trim((string) $wp['store_id']);
            $merged['live_store_password'] = (string) $wp['store_password'];
        } else {
            $merged['sandbox_store_id'] = trim((string) $wp['store_id']);
            $merged['sandbox_store_password'] = (string) $wp['store_password'];
        }

        $setting->update([
            'sslcommerz_settings' => $merged,
        ]);

        // Copy SSLCommerz footer payment banner locally from WP (read-only) & sync compliance footer
        $bannerCopied = false;
        $bannerUrl = $this->copyWpUploadToLocal('2026/02/Payment-Banner-5-1024x34.png', $bannerCopied)
            ?? $this->copyWpUploadToLocal('2026/02/Payment-Banner-5.png', $bannerCopied)
            ?? '/storage/wp-media/2026/02/Payment-Banner-5-1024x34.png';

        $footerDefaults = \App\Models\WebsiteSetting::defaultFooterSettings();
        $footerCurrent = is_array($setting->footer_settings) ? $setting->footer_settings : [];
        $mergedFooter = array_merge($footerDefaults, $footerCurrent, [
            'trade_license' => ! empty($footerCurrent['trade_license']) ? $footerCurrent['trade_license'] : 'TRAD/DSCC/022070/2025',
            'payment_banner_url' => $bannerUrl,
            'email' => $footerCurrent['email'] ?? 'support@thuhashop.com',
            'phone' => $footerCurrent['phone'] ?? '01643211561',
            'address' => $footerCurrent['address'] ?? '37/2, Pritam Zaman Tower (Level-10), Room No.-1104, Purana Paltan, Kalvert Road, Dhaka-1000',
        ]);
        $mergedFooter['column_2_links'] = [
            ['id' => '1', 'label' => 'Terms and Conditions', 'url' => '/terms'],
            ['id' => '2', 'label' => 'Return and Refund Policy', 'url' => '/refund-policy'],
            ['id' => '3', 'label' => 'Privacy Policy', 'url' => '/privacy-policy'],
            ['id' => '4', 'label' => 'About Us', 'url' => '/p/about-us'],
            ['id' => '5', 'label' => 'Contact Us', 'url' => '/p/contact'],
        ];

        $setting->update([
            'footer_settings' => $mergedFooter,
        ]);

        // Also sync Terms, Return & Refund Policy, Privacy Policy, About & Contact pages read-only from WP
        $pagesReport = $this->runPagesAndTeachers();

        // Also update any historical imported orders tagged 'shurjopay' -> 'sslcommerz' cleanly
        $ordersRenamed = DB::table('orders')->where('payment_method', 'shurjopay')->update(['payment_method' => 'sslcommerz']);
        $paymentsRenamed = DB::table('payments')->where('payment_method', 'shurjopay')->update(['payment_method' => 'sslcommerz']);

        \Illuminate\Support\Facades\Cache::forget('website_setting_current_v1');

        return [
            'imported' => true,
            'enabled' => $enabled,
            'environment' => $merged['environment'],
            'store_id' => trim((string) $wp['store_id']),
            'has_password' => ! empty($wp['store_password']),
            'payment_banner_url' => $bannerUrl,
            'banner_copied' => $bannerCopied,
            'trade_license' => $mergedFooter['trade_license'],
            'policy_pages_synced' => $pagesReport['pages_updated'] ?? [],
            'orders_renamed' => $ordersRenamed,
            'payments_renamed' => $paymentsRenamed,
        ];
    }

    /* =========================================================================
     * SHARED READ-ONLY MAPPING HELPERS
     * ========================================================================= */
    /**
     * @return array{0:array<string,int>,1:array<string,int>,2:array<int,array{slug:string,title:string}>,3:array<string,int>}
     */
    protected function buildWpLessonToLaravelMap(): array
    {
        $p = $this->prefix;
        $laravelLessonsByCourseSlug = [];
        $laravelLessonsByCourseTitle = [];
        $laravelLessonBySlugGlobal = [];
        foreach (DB::table('lessons')->select('id', 'course_id', 'slug', 'title')->cursor() as $l) {
            if ($l->slug) {
                $laravelLessonsByCourseSlug["{$l->course_id}:{$l->slug}"] = (int) $l->id;
                $laravelLessonBySlugGlobal[(string) $l->slug] = (int) $l->id;
            }
            $laravelLessonsByCourseTitle["{$l->course_id}:" . strtolower(trim((string) $l->title))] = (int) $l->id;
        }

        $wpPosts = $this->pdo->query(
            "SELECT ID, post_name, post_title FROM `{$p}posts` WHERE post_type IN ('sfwd-lessons','sfwd-topic')"
        )->fetchAll();
        $wpLessonMeta = [];
        foreach ($wpPosts as $wp) {
            $wpLessonMeta[(int) $wp['ID']] = [
                'slug' => (string) $wp['post_name'],
                'title' => strtolower(trim(html_entity_decode((string) $wp['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
            ];
        }

        return [$laravelLessonsByCourseSlug, $laravelLessonsByCourseTitle, $wpLessonMeta, $laravelLessonBySlugGlobal];
    }
    protected function ensureUserMap(): void
    {
        if (! empty($this->wpUserToLaravel)) {
            return;
        }
        $p = $this->prefix;

        $byPhone = [];
        $byEmail = [];
        foreach (DB::table('users')->select('id', 'phone', 'email')->cursor() as $u) {
            if ($u->phone) {
                $byPhone[$u->phone] = (int) $u->id;
            }
            if ($u->email) {
                $byEmail[strtolower(trim($u->email))] = (int) $u->id;
            }
        }

        $phoneMetaKeys = [
            'digits_phone', 'digits_phone_no', 'digt_countrycode', 'billing_phone',
            'phone', 'phone_number', 'mobile', 'mobile_number', 'user_phone', '_tutor_profile_phone_number',
        ];
        $metaPlaceholders = implode(',', array_fill(0, count($phoneMetaKeys), '?'));

        $lastId = 0;
        while (true) {
            $stmt = $this->pdo->prepare("SELECT ID, user_login, user_email FROM `{$p}users` WHERE ID > ? ORDER BY ID ASC LIMIT 1000");
            $stmt->execute([$lastId]);
            $rows = $stmt->fetchAll();
            if (empty($rows)) {
                break;
            }
            $ids = array_map(static fn ($r) => (int) $r['ID'], $rows);
            $lastId = end($ids);
            $in = implode(',', $ids);

            $mStmt = $this->pdo->prepare("SELECT user_id, meta_key, meta_value FROM `{$p}usermeta` WHERE user_id IN ({$in}) AND meta_key IN ({$metaPlaceholders})");
            $mStmt->execute($phoneMetaKeys);
            $metaByUid = [];
            foreach ($mStmt->fetchAll() as $mr) {
                $metaByUid[(int) $mr['user_id']][(string) $mr['meta_key']] = (string) ($mr['meta_value'] ?? '');
            }

            foreach ($rows as $r) {
                $wpId = (int) $r['ID'];
                $email = strtolower(trim((string) ($r['user_email'] ?? '')));
                $meta = $metaByUid[$wpId] ?? [];

                $lid = null;
                if ($email !== '' && isset($byEmail[$email])) {
                    $lid = $byEmail[$email];
                }
                if (! $lid) {
                    $phone = $this->extractPhone($r, $meta);
                    if ($phone && isset($byPhone[$phone])) {
                        $lid = $byPhone[$phone];
                    }
                }
                if (! $lid && isset($byPhone['wp-' . $wpId])) {
                    $lid = $byPhone['wp-' . $wpId];
                }
                if ($lid) {
                    $this->wpUserToLaravel[$wpId] = $lid;
                }
            }
        }
    }

    protected function ensureCourseAndBundleMaps(): void
    {
        if (! empty($this->wpCourseToLaravel) || ! empty($this->wpBundleToLaravel)) {
            return;
        }
        $p = $this->prefix;

        $cBySlug = [];
        $cByTitle = [];
        foreach (DB::table('courses')->select('id', 'slug', 'title')->cursor() as $c) {
            $cBySlug[$c->slug] = (int) $c->id;
            $cByTitle[strtolower(trim((string) $c->title))] = (int) $c->id;
        }
        foreach ($this->pdo->query("SELECT ID, post_name, post_title FROM `{$p}posts` WHERE post_type='sfwd-courses'")->fetchAll() as $w) {
            $slug = (string) $w['post_name'];
            $title = strtolower(trim(html_entity_decode((string) $w['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (isset($cBySlug[$slug])) {
                $this->wpCourseToLaravel[(int) $w['ID']] = $cBySlug[$slug];
            } elseif (isset($cByTitle[$title])) {
                $this->wpCourseToLaravel[(int) $w['ID']] = $cByTitle[$title];
            }
        }

        $bBySlug = [];
        $bByTitle = [];
        foreach (DB::table('course_bundles')->select('id', 'slug', 'title')->cursor() as $b) {
            $bBySlug[$b->slug] = (int) $b->id;
            $bByTitle[strtolower(trim((string) $b->title))] = (int) $b->id;
        }
        foreach ($this->pdo->query("SELECT ID, post_name, post_title FROM `{$p}posts` WHERE post_type='groups'")->fetchAll() as $w) {
            $slug = (string) $w['post_name'];
            $title = strtolower(trim(html_entity_decode((string) $w['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (isset($bBySlug[$slug])) {
                $this->wpBundleToLaravel[(int) $w['ID']] = $bBySlug[$slug];
            } elseif (isset($bByTitle[$title])) {
                $this->wpBundleToLaravel[(int) $w['ID']] = $bByTitle[$title];
            }
        }
    }

    protected function ensureProductMap(): void
    {
        if (! empty($this->wpProductToTarget)) {
            return;
        }
        $this->ensureCourseAndBundleMaps();
        $p = $this->prefix;

        $rows = $this->pdo->query(
            "SELECT post_id, meta_key, meta_value FROM `{$p}postmeta` WHERE meta_key IN ('_related_course','_related_group')"
        )->fetchAll();

        foreach ($rows as $r) {
            $prodId = (int) $r['post_id'];
            $val = @unserialize((string) $r['meta_value'], ['allowed_classes' => false]);
            $ids = is_array($val) ? array_map('intval', $val) : (is_numeric($r['meta_value']) ? [(int) $r['meta_value']] : []);

            foreach ($ids as $targetWpId) {
                if ($r['meta_key'] === '_related_course' && isset($this->wpCourseToLaravel[$targetWpId])) {
                    $this->wpProductToTarget[$prodId]['course_id'] = $this->wpCourseToLaravel[$targetWpId];
                    break;
                }
                if ($r['meta_key'] === '_related_group' && isset($this->wpBundleToLaravel[$targetWpId])) {
                    $this->wpProductToTarget[$prodId]['bundle_id'] = $this->wpBundleToLaravel[$targetWpId];
                    break;
                }
            }
        }
    }

    protected function upsertPolicyPage(string $slug, string $title, string $html, bool $isSystem = true): void
    {
        $blocks = [
            [
                'id' => 'policy_hero_' . $slug,
                'type' => 'cta_banner',
                'title' => $title . ' Banner',
                'settings' => [
                    'badge' => 'EdGenie Legal & Policy',
                    'title' => $title,
                    'subtitle' => 'EdGenie অনলাইন লার্নিং প্ল্যাটফর্মের নীতিমালা ও শর্তাবলী।',
                    'buttonText' => '',
                    'buttonLink' => '',
                    'bgColor' => 'slate',
                ],
            ],
            [
                'id' => 'policy_' . $slug . '_1',
                'type' => 'rich_text',
                'title' => $title,
                'settings' => [
                    'content' => $html,
                ],
            ],
        ];

        Page::updateOrCreate(
            ['slug' => $slug],
            [
                'title' => $title,
                'status' => 'published',
                'layout_type' => 'builder',
                'is_system' => $isSystem,
                'meta_title' => "{$title} - EdGenie",
                'blocks' => $blocks,
            ]
        );
    }

    protected function cleanPolicyHtml(string $raw): string
    {
        $html = preg_replace('/<!--.*?-->/s', '', $raw) ?? $raw;
        $html = preg_replace('/\[\/?[a-zA-Z0-9_-]+[^\]]*\]/', '', $html) ?? $html;
        [$html] = $this->rewriteWpMediaUrlsInText($html);
        return trim($this->rebrandText($html));
    }

    /**
     * @return array{0:string,1:int}
     */
    protected function rewriteWpMediaUrlsInText(string $text): array
    {
        $copied = 0;
        $rewritten = preg_replace_callback(
            '#https?://(?:www\.)?thuhashop\.com/wp-content/uploads/([^\s"\'<>\\\\)]+)#i',
            function (array $m) use (&$copied): string {
                $rawRel = preg_replace('/[?#].*$/', '', $m[1]) ?? $m[1];
                $relRaw = ltrim(rawurldecode($rawRel), '/');
                if ($relRaw === '' || str_contains($relRaw, '..')) {
                    return $m[0];
                }
                $localUrl = $this->copyWpUploadToLocal($relRaw, $wasCopied);
                if ($wasCopied) {
                    $copied++;
                }
                return $localUrl ?? $m[0];
            },
            $text
        );

        return [$rewritten ?? $text, $copied];
    }

    protected function resolveWpUploadSource(string $relPath): ?array
    {
        if ($this->wpRoot === '' || str_contains($relPath, '..')) {
            return null;
        }
        $src = $this->wpRoot . '/wp-content/uploads/' . $relPath;
        if (is_file($src)) {
            return [$src, $relPath];
        }
        // Fallback: try unresized original if WordPress thumbnail -WxH is missing
        $origRel = preg_replace('/-\d+x\d+(?=\.[A-Za-z0-9]+$)/', '', $relPath);
        if ($origRel && $origRel !== $relPath) {
            $origSrc = $this->wpRoot . '/wp-content/uploads/' . $origRel;
            if (is_file($origSrc)) {
                return [$origSrc, $origRel];
            }
        }
        return null;
    }

    protected function copyWpUploadToLocal(string $relPath, ?bool &$wasCopied = false): ?string
    {
        $wasCopied = false;
        $resolved = $this->resolveWpUploadSource($relPath);
        if (! $resolved) {
            return null;
        }
        [$src, $actualRel] = $resolved;
        $destRoot = storage_path('app/public/wp-media');
        $dest = $destRoot . '/' . $actualRel;
        if (! is_file($dest)) {
            $dir = dirname($dest);
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (! @copy($src, $dest)) {
                return null;
            }
            $wasCopied = true;
        }
        $encoded = implode('/', array_map('rawurlencode', explode('/', $actualRel)));
        return '/storage/wp-media/' . $encoded;
    }

    protected function copyWpUploadToPrivateAttachment(string $relPath, ?bool &$wasCopied = false, ?int &$fileSize = 0): ?string
    {
        $wasCopied = false;
        $fileSize = 0;
        $resolved = $this->resolveWpUploadSource($relPath);
        if (! $resolved) {
            return null;
        }
        [$src, $actualRel] = $resolved;
        $privateRel = 'private/attachments/wp-media/' . $actualRel;
        $dest = \Illuminate\Support\Facades\Storage::disk('local')->path($privateRel);
        if (! is_file($dest)) {
            $dir = dirname($dest);
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (! @copy($src, $dest)) {
                return null;
            }
            $wasCopied = true;
        }
        $fileSize = @filesize($dest) ?: 0;
        return $privateRel;
    }

    protected function rebrandText(string $text): string
    {
        return str_ireplace(['thuhashop.com', 'ThuhaShop', 'Thuha Shop', 'Monologue Edu'], ['EdGenie', 'EdGenie', 'EdGenie', 'EdGenie'], $text);
    }

    protected function mapWooOrderStatus(string $wpStatus): array
    {
        return match ($wpStatus) {
            'wc-completed' => [Order::PAYMENT_PAID, Order::ORDER_COMPLETED, Payment::STATUS_APPROVED],
            'wc-processing' => [Order::PAYMENT_PAID, Order::ORDER_PROCESSING, Payment::STATUS_APPROVED],
            'wc-refunded' => [Order::PAYMENT_REFUNDED, Order::ORDER_CANCELLED, Payment::STATUS_REJECTED],
            'wc-cancelled' => [Order::PAYMENT_CANCELLED, Order::ORDER_CANCELLED, Payment::STATUS_REJECTED],
            'wc-failed' => [Order::PAYMENT_FAILED, Order::ORDER_CANCELLED, Payment::STATUS_REJECTED],
            default => [Order::PAYMENT_PENDING, Order::ORDER_PROCESSING, Payment::STATUS_PENDING],
        };
    }

    protected function normalizePaymentMethod(string $raw, float $amount): string
    {
        if ($amount <= 0) {
            return 'free';
        }
        if (str_contains($raw, 'bkash')) {
            return 'bkash';
        }
        if (str_contains($raw, 'nagad')) {
            return 'nagad';
        }
        if (str_contains($raw, 'rocket')) {
            return 'rocket';
        }
        if (str_contains($raw, 'shurjo') || str_contains($raw, 'ssl') || str_contains($raw, 'uddokta')) {
            return 'sslcommerz';
        }
        return 'manual';
    }

    protected function parseNumericPrice(mixed $val): float
    {
        if ($val === null || $val === '') {
            return 0.0;
        }
        $clean = preg_replace('/[^0-9.]/', '', (string) $val);
        return is_numeric($clean) ? (float) $clean : 0.0;
    }

    protected function extractPhone(array $row, array $meta): ?string
    {
        $cands = [];
        if (! empty($meta['digits_phone'])) {
            $cands[] = $meta['digits_phone'];
        }
        if (! empty($meta['digits_phone_no'])) {
            if (! empty($meta['digt_countrycode'])) {
                $cands[] = $meta['digt_countrycode'] . $meta['digits_phone_no'];
            }
            $cands[] = $meta['digits_phone_no'];
        }
        foreach (['billing_phone', 'phone', 'phone_number', 'mobile', 'mobile_number', 'user_phone', '_tutor_profile_phone_number'] as $k) {
            if (! empty($meta[$k])) {
                $cands[] = $meta[$k];
            }
        }
        if (! empty($row['user_login'])) {
            $cands[] = (string) $row['user_login'];
        }
        foreach ($cands as $raw) {
            $norm = User::normalizePhone($raw);
            if ($norm && User::isValidPhoneNumber($norm)) {
                return $norm;
            }
        }
        return null;
    }

    protected function sanitizeTs(?string $ts, string $fallback): string
    {
        if (empty($ts) || str_starts_with($ts, '0000-00-00')) {
            return $fallback;
        }
        $p = strtotime($ts);
        return $p !== false ? date('Y-m-d H:i:s', $p) : $fallback;
    }

    /**
     * @return array{host:string,port:int,database:string,username:string,password:string,prefix:string}|null
     */
    protected function parseWpConfig(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read wp-config.php at: {$path}");
            return null;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }
        $extract = static function (string $name, string $src): ?string {
            if (preg_match("/define\s*\(\s*['\"]" . preg_quote($name, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                return $m[1];
            }
            return null;
        };

        $dbName = $extract('DB_NAME', $content);
        $dbUser = $extract('DB_USER', $content);
        $dbPass = $extract('DB_PASSWORD', $content) ?? '';
        $dbHostRaw = $extract('DB_HOST', $content) ?: '127.0.0.1';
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
            return null;
        }

        return [
            'host' => $host,
            'port' => $port,
            'database' => $dbName,
            'username' => $dbUser,
            'password' => $dbPass,
            'prefix' => $prefix,
        ];
    }
}
