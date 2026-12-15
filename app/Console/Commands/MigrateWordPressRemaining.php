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
                            {--step=inspect : Step to run: inspect, delta, prices-thumbs, coupons, orders, progress, exam-results, pages-teachers, all}
                            {--wp-config=/home/u825551938/domains/thuhashop.com/public_html/wp-config.php : Path to source WP wp-config.php (read-only)}
                            {--wp-root=/home/u825551938/domains/thuhashop.com/public_html : Source WP root (read-only)}
                            {--sleep-ms=15 : Throttle delay in ms between chunks to protect live site}';

    protected $description = 'Safely migrate remaining read-only data from thuhashop.com (delta, prices/thumbs, coupons, orders, lesson progress, exam history, pages & teacher profiles)';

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
                ? ['delta', 'prices-thumbs', 'coupons', 'orders', 'progress', 'exam-results', 'pages-teachers']
                : [$step];

            foreach ($stepsToRun as $s) {
                $report[$s] = match ($s) {
                    'delta' => $this->runDelta(),
                    'prices-thumbs' => $this->runPricesAndThumbs(),
                    'coupons' => $this->runCoupons(),
                    'orders' => $this->runOrders(),
                    'progress' => $this->runLessonProgress(),
                    'exam-results' => $this->runExamResults(),
                    'pages-teachers' => $this->runPagesAndTeachers(),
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
                "SELECT ID, post_title, post_name FROM `{$p}posts` WHERE post_type='page' AND post_status='publish' AND (LOWER(post_name) LIKE '%term%' OR LOWER(post_name) LIKE '%privacy%' OR LOWER(post_name) LIKE '%refund%' OR LOWER(post_name) LIKE '%return%' OR LOWER(post_title) LIKE '%term%' OR LOWER(post_title) LIKE '%privacy%' OR LOWER(post_title) LIKE '%refund%') LIMIT 20"
            )->fetchAll(),
            'laravel_current' => [
                'courses_without_thumb' => DB::table('courses')->whereNull('thumbnail')->orWhere('thumbnail', '')->count(),
                'courses_zero_price' => DB::table('courses')->where('price', '<=', 0)->count(),
                'bundles_without_thumb' => DB::table('course_bundles')->whereNull('thumbnail')->orWhere('thumbnail', '')->count(),
                'bundles_zero_price' => DB::table('course_bundles')->where('regular_price', '<=', 0)->count(),
                'orders' => DB::table('orders')->count(),
                'coupons' => DB::table('coupons')->count(),
                'lesson_progress' => DB::table('lesson_progress')->count(),
                'exam_submissions' => DB::table('exam_submissions')->count(),
                'teacher_profiles' => DB::table('teacher_profiles')->count(),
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

        // Preload Laravel user email/phone fallback map for guest orders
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

            // Load order line items -> product_id
            $orderProducts = [];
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
                    $courseId = (int) (DB::table('enrollments')->where('user_id', $laravelUserId)->value('course_id') ?? $fallbackCourseId);
                }

                $finalAmount = (float) ($useHpos ? ($row['total_amount'] ?? 0) : ($m['_order_total'] ?? 0));
                $discount = (float) ($m['_cart_discount'] ?? 0);
                $originalPrice = max($finalAmount, $finalAmount + $discount);

                [$payStatus, $ordStatus, $paymentRowStatus] = $this->mapWooOrderStatus((string) ($row['status'] ?? ''));

                $pmRaw = strtolower((string) ($useHpos ? ($row['payment_method'] ?? '') : ($m['_payment_method'] ?? '')));
                $paymentMethod = $this->normalizePaymentMethod($pmRaw, $finalAmount);
                $trxRef = trim((string) ($useHpos ? ($row['transaction_id'] ?? '') : ($m['_transaction_id'] ?? '')));
                $createdAt = $this->sanitizeTs($row['date_created_gmt'] ?? null, $now);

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

                $newOrderId = DB::table('orders')->insertGetId($orderInsert);
                $existingOrderNos[$orderNo] = true;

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

        // Build WP lesson/topic post_id -> [laravel_lesson_id, laravel_course_id]
        $laravelLessonsByCourseSlug = [];
        $laravelLessonsByCourseTitle = [];
        foreach (DB::table('lessons')->select('id', 'course_id', 'slug', 'title')->cursor() as $l) {
            if ($l->slug) {
                $laravelLessonsByCourseSlug["{$l->course_id}:{$l->slug}"] = (int) $l->id;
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
     * STEP 7: STATIC POLICY PAGES & TEACHER PROFILES
     * ========================================================================= */
    protected function runPagesAndTeachers(): array
    {
        $p = $this->prefix;
        $this->ensureUserMap();

        // A) Sync Terms & Conditions, Return/Refund, Privacy Policy from WP pages
        $wpPages = $this->pdo->query(
            "SELECT ID, post_title, post_name, post_content
             FROM `{$p}posts`
             WHERE post_type = 'page' AND post_status = 'publish'
               AND (
                    LOWER(post_name) LIKE '%term%' OR LOWER(post_name) LIKE '%privacy%'
                 OR LOWER(post_name) LIKE '%refund%' OR LOWER(post_name) LIKE '%return%'
                 OR LOWER(post_title) LIKE '%term%' OR LOWER(post_title) LIKE '%privacy%'
                 OR LOWER(post_title) LIKE '%refund%'
               )"
        )->fetchAll();

        $pagesUpdated = [];
        $termsChunks = [];
        $privacyChunks = [];

        foreach ($wpPages as $wp) {
            $slugL = strtolower((string) $wp['post_name']);
            $titleL = strtolower((string) $wp['post_title']);
            $cleanHtml = $this->cleanPolicyHtml((string) $wp['post_content']);
            if (mb_strlen(strip_tags($cleanHtml)) < 40) {
                continue;
            }
            if (str_contains($slugL, 'privacy') || str_contains($titleL, 'privacy')) {
                $privacyChunks[] = "<h2>" . e($this->rebrandText((string) $wp['post_title'])) . "</h2>\n" . $cleanHtml;
            } elseif (str_contains($slugL, 'term') || str_contains($slugL, 'refund') || str_contains($slugL, 'return') || str_contains($titleL, 'term') || str_contains($titleL, 'refund')) {
                $termsChunks[] = "<h2>" . e($this->rebrandText((string) $wp['post_title'])) . "</h2>\n" . $cleanHtml;
            }
        }

        if (! empty($privacyChunks)) {
            $this->upsertPolicyPage('privacy-policy', 'Privacy Policy', implode("\n<hr />\n", $privacyChunks));
            $pagesUpdated[] = 'privacy-policy';
        }
        if (! empty($termsChunks)) {
            $this->upsertPolicyPage('terms', 'Terms, Conditions & Refund Policy', implode("\n<hr />\n", $termsChunks));
            $pagesUpdated[] = 'terms';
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
     * SHARED READ-ONLY MAPPING HELPERS
     * ========================================================================= */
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

    protected function upsertPolicyPage(string $slug, string $title, string $html): void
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
                'is_system' => true,
                'meta_title' => "{$title} - EdGenie",
                'blocks' => $blocks,
            ]
        );
    }

    protected function cleanPolicyHtml(string $raw): string
    {
        $html = preg_replace('/<!--.*?-->/s', '', $raw) ?? $raw;
        $html = preg_replace('/\[\/?[a-zA-Z0-9_-]+[^\]]*\]/', '', $html) ?? $html;
        return trim($this->rebrandText($html));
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
            return 'shurjopay';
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
