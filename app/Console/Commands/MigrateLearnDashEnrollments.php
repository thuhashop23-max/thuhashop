<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\CourseBundle;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;

class MigrateLearnDashEnrollments extends Command
{
    protected $signature = 'migrate:learndash-enrollments
                            {--wp-config= : Path to WordPress wp-config.php (read-only)}
                            {--wp-root=/home/u825551938/domains/thuhashop.com/public_html : Source WordPress root path for local read-only thumbnail copy}
                            {--thumbnails-only : Only copy and update course/bundle thumbnails (including linked WooCommerce product thumbnails)}
                            {--chunk=500 : Number of WP users to scan per batch (indexed by user_id)}
                            {--sleep-ms=20 : Milliseconds to pause between batches to protect live site}';

    protected $description = 'Safely migrate LearnDash course & group student enrollments and copy all course/bundle thumbnails locally (read-only on source)';

    public function handle(): int
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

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
        $postmetaT = "`{$prefix}postmeta`";
        $usersT = "`{$prefix}users`";
        $usermetaT = "`{$prefix}usermeta`";

        $logPath = storage_path('logs/enrollment-migration.log');
        $log = static function (string $msg) use ($logPath): void {
            @file_put_contents($logPath, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
        };
        $log('--- Starting LearnDash Enrollments & Local Thumbnails Migration (read-only on source) ---');

        // 1. Copy all Course and Bundle thumbnails locally (including linked WooCommerce product thumbnails!)
        $wpToLaravelCourse = $this->buildCourseMap($pdo, $postsT);
        $wpToLaravelBundle = $this->buildBundleMap($pdo, $postsT);
        $thumbStats = $this->migrateThumbnailsLocally(
            rtrim((string) $this->option('wp-root'), '/'),
            $pdo,
            $postsT,
            $postmetaT,
            $wpToLaravelCourse,
            $wpToLaravelBundle
        );
        $msg = "Thumbnails copied: {$thumbStats['copied']}, reused: {$thumbStats['reused']}, updated courses: {$thumbStats['courses_updated']}, updated bundles: {$thumbStats['bundles_updated']}, missing: {$thumbStats['missing']}";
        $this->line($msg);
        $log($msg);

        if ($this->option('thumbnails-only')) {
            return Command::SUCCESS;
        }

        $log('Mapped WP courses to Laravel courses: ' . count($wpToLaravelCourse));

        // 3. Build WP Group ID -> [WP Course IDs] map (from learndash_group_enrolled_{gid} on courses)
        $wpGroupToWpCourses = $this->buildGroupCourseMap($pdo, $postmetaT, array_keys($wpToLaravelCourse));
        $log('Mapped WP groups with courses: ' . count($wpGroupToWpCourses));

        // 4. Preload Laravel users lookup (phone -> id, email -> id)
        $laravelUserByPhone = [];
        $laravelUserByEmail = [];
        foreach (DB::table('users')->select('id', 'phone', 'email')->cursor() as $u) {
            if (! empty($u->phone)) {
                $laravelUserByPhone[$u->phone] = (int) $u->id;
            }
            if (! empty($u->email)) {
                $laravelUserByEmail[strtolower(trim((string) $u->email))] = (int) $u->id;
            }
        }

        // Preload existing enrollments (user_id:course_id => true) to skip duplicates in O(1)
        $existingEnrollments = [];
        foreach (DB::table('enrollments')->select('user_id', 'course_id')->cursor() as $en) {
            $existingEnrollments["{$en->user_id}:{$en->course_id}"] = true;
        }

        $chunkSize = max(100, min(2000, (int) $this->option('chunk')));
        $sleepUs = max(0, (int) $this->option('sleep-ms')) * 1000;

        $phoneMetaKeys = [
            'digits_phone', 'digits_phone_no', 'digt_countrycode', 'billing_phone',
            'phone', 'phone_number', 'mobile', 'mobile_number', 'user_phone', '_tutor_profile_phone_number',
        ];

        $lastWpUserId = 0;
        $wpUsersScanned = 0;
        $wpUsersMatched = 0;
        $directEnrollmentsFound = 0;
        $groupEnrollmentsFound = 0;
        $newEnrollmentsInserted = 0;
        $skippedExisting = 0;

        $userStmt = $pdo->prepare(
            "SELECT ID, user_login, user_email
             FROM {$usersT}
             WHERE ID > ?
             ORDER BY ID ASC
             LIMIT {$chunkSize}"
        );

        $now = now()->toDateTimeString();

        while (true) {
            $userStmt->execute([$lastWpUserId]);
            $batch = $userStmt->fetchAll();
            if (empty($batch)) {
                break;
            }

            $ids = array_map(static fn ($r) => (int) $r['ID'], $batch);
            $lastWpUserId = end($ids);
            $idCsv = implode(',', $ids);

            // Single indexed query on wp_usermeta for this batch of 500 user IDs:
            // fetches phone keys + LearnDash course access keys + LearnDash group membership keys!
            $metaRows = $pdo->query(
                "SELECT user_id, meta_key, meta_value
                 FROM {$usermetaT}
                 WHERE user_id IN ({$idCsv})
                   AND (
                       meta_key IN ('digits_phone','digits_phone_no','digt_countrycode','billing_phone','phone','phone_number','mobile','mobile_number','user_phone','_tutor_profile_phone_number')
                       OR meta_key LIKE 'course\\_%\\_access\\_from'
                       OR meta_key LIKE 'learndash\\_group\\_users\\_%'
                   )"
            )->fetchAll();

            $phonesByWpUid = [];
            $directCoursesByWpUid = []; // wp_uid => [wp_course_id => unix_ts]
            $groupsByWpUid = [];        // wp_uid => [wp_group_id => true]

            foreach ($metaRows as $mr) {
                $uid = (int) $mr['user_id'];
                $mk = (string) $mr['meta_key'];
                $mv = trim((string) ($mr['meta_value'] ?? ''));

                if (in_array($mk, $phoneMetaKeys, true)) {
                    if ($mv !== '' && ! isset($phonesByWpUid[$uid][$mk])) {
                        $phonesByWpUid[$uid][$mk] = $mv;
                    }
                } elseif (preg_match('/^course_(\d+)_access_from$/', $mk, $cm)) {
                    $wcid = (int) $cm[1];
                    if (isset($wpToLaravelCourse[$wcid])) {
                        $ts = ctype_digit($mv) && (int) $mv > 946684800 ? (int) $mv : 0;
                        $directCoursesByWpUid[$uid][$wcid] = $ts;
                    }
                } elseif (preg_match('/^learndash_group_users_(\d+)$/', $mk, $gm)) {
                    $wgid = (int) $gm[1];
                    if ($mv !== '' && $mv !== '0' && ! empty($wpGroupToWpCourses[$wgid])) {
                        $groupsByWpUid[$uid][$wgid] = true;
                    }
                }
            }

            $toInsert = [];

            foreach ($batch as $wpUser) {
                $wpUsersScanned++;
                $wpUid = (int) $wpUser['ID'];

                $hasDirect = ! empty($directCoursesByWpUid[$wpUid]);
                $hasGroup = ! empty($groupsByWpUid[$wpUid]);
                if (! $hasDirect && ! $hasGroup) {
                    continue;
                }

                // Match WP user -> Laravel user_id
                $laravelUserId = $this->resolveLaravelUserId(
                    $wpUser,
                    $phonesByWpUid[$wpUid] ?? [],
                    $laravelUserByPhone,
                    $laravelUserByEmail
                );
                if (! $laravelUserId) {
                    continue;
                }
                $wpUsersMatched++;

                // Collect all courses for this user (direct + expanded from groups)
                $courseAccessTs = []; // laravel_course_id => earliest_ts

                if ($hasDirect) {
                    foreach ($directCoursesByWpUid[$wpUid] as $wcid => $ts) {
                        $lcid = $wpToLaravelCourse[$wcid];
                        $directEnrollmentsFound++;
                        if (! isset($courseAccessTs[$lcid]) || ($ts > 0 && ($courseAccessTs[$lcid] === 0 || $ts < $courseAccessTs[$lcid]))) {
                            $courseAccessTs[$lcid] = $ts;
                        }
                    }
                }

                if ($hasGroup) {
                    foreach (array_keys($groupsByWpUid[$wpUid]) as $wgid) {
                        $groupEnrollmentsFound++;
                        foreach ($wpGroupToWpCourses[$wgid] as $wcid) {
                            if (isset($wpToLaravelCourse[$wcid])) {
                                $lcid = $wpToLaravelCourse[$wcid];
                                if (! isset($courseAccessTs[$lcid])) {
                                    $courseAccessTs[$lcid] = 0;
                                }
                            }
                        }
                    }
                }

                foreach ($courseAccessTs as $lcid => $ts) {
                    $pairKey = "{$laravelUserId}:{$lcid}";
                    if (isset($existingEnrollments[$pairKey])) {
                        $skippedExisting++;
                        continue;
                    }

                    $enrolledAt = $ts > 946684800 ? date('Y-m-d H:i:s', $ts) : $now;
                    $accessKey = 'MN-' . strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4));

                    $toInsert[] = [
                        'user_id' => $laravelUserId,
                        'course_id' => $lcid,
                        'order_id' => null,
                        'status' => Enrollment::STATUS_ACTIVE,
                        'access_key' => $accessKey,
                        'enrolled_at' => $enrolledAt,
                        'expires_at' => null,
                        'created_at' => $enrolledAt,
                        'updated_at' => $now,
                    ];
                    $existingEnrollments[$pairKey] = true;
                }
            }

            if (! empty($toInsert)) {
                foreach (array_chunk($toInsert, 500) as $insChunk) {
                    $inserted = DB::table('enrollments')->insertOrIgnore($insChunk);
                    $newEnrollmentsInserted += $inserted;
                }
            }

            if ($wpUsersScanned % 2500 === 0) {
                $log("Progress: {$wpUsersScanned} WP users scanned | matched_with_enrollments={$wpUsersMatched}, inserted={$newEnrollmentsInserted}");
            }

            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
        }

        $totalEnrollmentsNow = DB::table('enrollments')->count();
        $distinctEnrolledStudents = DB::table('enrollments')->distinct('user_id')->count('user_id');

        $summary = [
            'LearnDash enrollments & thumbnails migration completed safely (read-only on source)!',
            "Course/Bundle thumbnails copied locally to /storage/course-media/: {$thumbStats['copied']} (reused: {$thumbStats['reused']}, missing: {$thumbStats['missing']}) | updated courses: {$thumbStats['courses_updated']}, bundles: {$thumbStats['bundles_updated']}",
            "WP users scanned: {$wpUsersScanned} | matched students with enrollments: {$wpUsersMatched}",
            "Direct course access records: {$directEnrollmentsFound} | Group membership records: {$groupEnrollmentsFound}",
            "New enrollments inserted: {$newEnrollmentsInserted} (skipped already existing: {$skippedExisting})",
            "Total enrollments now in main.thuhashop.com: {$totalEnrollmentsNow} across {$distinctEnrolledStudents} students",
        ];

        foreach ($summary as $line) {
            $this->line($line);
            $log($line);
        }

        return Command::SUCCESS;
    }

    /**
     * @param array<int, int> $wpToLaravelCourse
     * @param array<int, int> $wpToLaravelBundle
     * @return array{copied:int,reused:int,missing:int,courses_updated:int,bundles_updated:int}
     */
    protected function migrateThumbnailsLocally(
        string $wpRoot,
        PDO $pdo,
        string $postsT,
        string $postmetaT,
        array $wpToLaravelCourse,
        array $wpToLaravelBundle
    ): array {
        $destRoot = storage_path('app/public/course-media');
        if (! is_dir($destRoot)) {
            @mkdir($destRoot, 0755, true);
        }

        $stats = ['copied' => 0, 'reused' => 0, 'missing' => 0, 'courses_updated' => 0, 'bundles_updated' => 0];

        $copyRelPath = static function (?string $relRaw) use ($wpRoot, $destRoot, &$stats): ?string {
            if (! $relRaw) {
                return null;
            }
            $relPath = $relRaw;
            if (preg_match('#(?:https?://(?:www\.)?thuhashop\.com)?/wp-content/uploads/([^\s"\'?\#]+)#i', $relRaw, $m)) {
                $relPath = rawurldecode($m[1]);
            }
            $relPath = ltrim($relPath, '/');
            if ($relPath === '' || str_contains($relPath, '..')) {
                return null;
            }

            $srcFile = $wpRoot . '/wp-content/uploads/' . $relPath;
            if (! is_file($srcFile)) {
                $stats['missing']++;
                return null;
            }

            $destFile = $destRoot . '/' . $relPath;
            $publicUrl = '/storage/course-media/' . implode('/', array_map('rawurlencode', explode('/', $relPath)));

            if (is_file($destFile)) {
                $stats['reused']++;
                return $publicUrl;
            }

            $destDir = dirname($destFile);
            if (! is_dir($destDir)) {
                @mkdir($destDir, 0755, true);
            }

            if (@copy($srcFile, $destFile)) {
                $stats['copied']++;
                return $publicUrl;
            }

            $stats['missing']++;
            return null;
        };

        // A) Copy any existing thuhashop.com thumbnails on courses & bundles
        foreach (Course::withTrashed()->whereNotNull('thumbnail')->cursor() as $course) {
            $raw = $course->getRawOriginal('thumbnail');
            if ($raw && str_contains($raw, 'wp-content/uploads/')) {
                $localUrl = $copyRelPath($raw);
                if ($localUrl) {
                    DB::table('courses')->where('id', $course->id)->update(['thumbnail' => $localUrl]);
                    $stats['courses_updated']++;
                }
            }
        }

        foreach (CourseBundle::withTrashed()->whereNotNull('thumbnail')->cursor() as $bundle) {
            $raw = $bundle->getRawOriginal('thumbnail');
            if ($raw && str_contains($raw, 'wp-content/uploads/')) {
                $localUrl = $copyRelPath($raw);
                if ($localUrl) {
                    DB::table('course_bundles')->where('id', $bundle->id)->update(['thumbnail' => $localUrl]);
                    $stats['bundles_updated']++;
                }
            }
        }

        // B) Pull thumbnails from linked WooCommerce products (_related_course / _related_group + _thumbnail_id)
        $prodRows = $pdo->query(
            "SELECT pm.post_id, pm.meta_key, pm.meta_value
             FROM {$postmetaT} pm
             INNER JOIN {$postsT} p ON p.ID = pm.post_id
             WHERE p.post_type = 'product'
               AND p.post_status IN ('publish', 'private', 'draft')
               AND pm.meta_key IN ('_related_course', '_related_group', '_thumbnail_id')"
        )->fetchAll();

        $byProduct = [];
        $thumbIds = [];
        foreach ($prodRows as $r) {
            $pid = (int) $r['post_id'];
            $byProduct[$pid][$r['meta_key']] = (string) $r['meta_value'];
            if ($r['meta_key'] === '_thumbnail_id' && ctype_digit((string) $r['meta_value'])) {
                $thumbIds[] = (int) $r['meta_value'];
            }
        }

        if (! empty($thumbIds)) {
            $tCsv = implode(',', array_values(array_unique($thumbIds)));
            $fileRows = $pdo->query(
                "SELECT post_id, meta_value FROM {$postmetaT}
                 WHERE post_id IN ({$tCsv}) AND meta_key = '_wp_attached_file'"
            )->fetchAll();
            $fileByThumbId = [];
            foreach ($fileRows as $fr) {
                $fileByThumbId[(int) $fr['post_id']] = trim((string) $fr['meta_value']);
            }

            foreach ($byProduct as $pm) {
                $tid = isset($pm['_thumbnail_id']) && ctype_digit($pm['_thumbnail_id']) ? (int) $pm['_thumbnail_id'] : 0;
                if (! $tid || empty($fileByThumbId[$tid])) {
                    continue;
                }
                $relFile = $fileByThumbId[$tid];

                if (! empty($pm['_related_course'])) {
                    $relCourses = @unserialize($pm['_related_course'], ['allowed_classes' => false]);
                    if (is_array($relCourses) && count($relCourses) === 1) {
                        $wcid = (int) reset($relCourses);
                        if (isset($wpToLaravelCourse[$wcid])) {
                            $lcid = $wpToLaravelCourse[$wcid];
                            $cur = DB::table('courses')->where('id', $lcid)->value('thumbnail');
                            if (empty($cur)) {
                                $localUrl = $copyRelPath($relFile);
                                if ($localUrl) {
                                    DB::table('courses')->where('id', $lcid)->update(['thumbnail' => $localUrl]);
                                    $stats['courses_updated']++;
                                }
                            }
                        }
                    }
                }

                if (! empty($pm['_related_group'])) {
                    $relGroups = @unserialize($pm['_related_group'], ['allowed_classes' => false]);
                    if (is_array($relGroups)) {
                        foreach ($relGroups as $wgidRaw) {
                            $wgid = (int) $wgidRaw;
                            if (isset($wpToLaravelBundle[$wgid])) {
                                $lbid = $wpToLaravelBundle[$wgid];
                                $cur = DB::table('course_bundles')->where('id', $lbid)->value('thumbnail');
                                if (empty($cur)) {
                                    $localUrl = $copyRelPath($relFile);
                                    if ($localUrl) {
                                        DB::table('course_bundles')->where('id', $lbid)->update(['thumbnail' => $localUrl]);
                                        $stats['bundles_updated']++;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * @return array<int, int>
     */
    protected function buildBundleMap(PDO $pdo, string $postsT): array
    {
        $laravelByTitle = [];
        $laravelBySlug = [];
        foreach (CourseBundle::withTrashed()->select('id', 'title', 'slug')->cursor() as $b) {
            $laravelByTitle[mb_strtolower(trim($b->title))] = (int) $b->id;
            $laravelBySlug[mb_strtolower(trim($b->slug))] = (int) $b->id;
        }

        $map = [];
        $wpGroups = $pdo->query("SELECT ID, post_title, post_name FROM {$postsT} WHERE post_type = 'groups' AND post_status IN ('publish','draft','private')")->fetchAll();
        foreach ($wpGroups as $wg) {
            $wid = (int) $wg['ID'];
            $title = mb_strtolower(trim(html_entity_decode((string) $wg['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $slug = mb_strtolower(Str::slug(urldecode((string) $wg['post_name'])));

            if (isset($laravelByTitle[$title])) {
                $map[$wid] = $laravelByTitle[$title];
            } elseif ($slug !== '' && isset($laravelBySlug[$slug])) {
                $map[$wid] = $laravelBySlug[$slug];
            }
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $wpUser
     * @param array<string, string> $meta
     * @param array<string, int> $byPhone
     * @param array<string, int> $byEmail
     */
    protected function resolveLaravelUserId(array $wpUser, array $meta, array $byPhone, array $byEmail): ?int
    {
        $candidates = [];
        if (! empty($meta['digits_phone'])) {
            $candidates[] = $meta['digits_phone'];
        }
        if (! empty($meta['digits_phone_no'])) {
            if (! empty($meta['digt_countrycode'])) {
                $candidates[] = $meta['digt_countrycode'] . $meta['digits_phone_no'];
            }
            $candidates[] = $meta['digits_phone_no'];
        }
        foreach (['billing_phone', 'phone', 'phone_number', 'mobile', 'mobile_number', 'user_phone', '_tutor_profile_phone_number'] as $k) {
            if (! empty($meta[$k])) {
                $candidates[] = $meta[$k];
            }
        }
        if (! empty($wpUser['user_login'])) {
            $candidates[] = (string) $wpUser['user_login'];
        }

        foreach ($candidates as $raw) {
            $norm = User::normalizePhone($raw);
            if ($norm && isset($byPhone[$norm])) {
                return $byPhone[$norm];
            }
        }

        $email = ! empty($wpUser['user_email']) ? strtolower(trim((string) $wpUser['user_email'])) : '';
        if ($email !== '' && isset($byEmail[$email])) {
            return $byEmail[$email];
        }

        return null;
    }

    /**
     * @return array<int, int>
     */
    protected function buildCourseMap(PDO $pdo, string $postsT): array
    {
        $laravelByTitle = [];
        $laravelBySlug = [];
        foreach (Course::withTrashed()->select('id', 'title', 'slug')->cursor() as $c) {
            $laravelByTitle[mb_strtolower(trim($c->title))] = (int) $c->id;
            $laravelBySlug[mb_strtolower(trim($c->slug))] = (int) $c->id;
        }

        $map = [];
        $wpCourses = $pdo->query("SELECT ID, post_title, post_name FROM {$postsT} WHERE post_type = 'sfwd-courses' AND post_status IN ('publish','draft','private')")->fetchAll();
        foreach ($wpCourses as $wc) {
            $wid = (int) $wc['ID'];
            $title = mb_strtolower(trim(html_entity_decode((string) $wc['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $slug = mb_strtolower(Str::slug(urldecode((string) $wc['post_name'])));

            if (isset($laravelByTitle[$title])) {
                $map[$wid] = $laravelByTitle[$title];
            } elseif ($slug !== '' && isset($laravelBySlug[$slug])) {
                $map[$wid] = $laravelBySlug[$slug];
            }
        }
        return $map;
    }

    /**
     * @param array<int, int> $wpCourseIds
     * @return array<int, array<int, int>>
     */
    protected function buildGroupCourseMap(PDO $pdo, string $postmetaT, array $wpCourseIds): array
    {
        if (empty($wpCourseIds)) {
            return [];
        }
        $csv = implode(',', array_map('intval', $wpCourseIds));
        $rows = $pdo->query(
            "SELECT post_id, meta_key
             FROM {$postmetaT}
             WHERE post_id IN ({$csv})
               AND meta_key LIKE 'learndash_group_enrolled_%'"
        )->fetchAll();

        $map = [];
        foreach ($rows as $r) {
            if (preg_match('/^learndash_group_enrolled_(\d+)$/', (string) $r['meta_key'], $m)) {
                $gid = (int) $m[1];
                $cid = (int) $r['post_id'];
                $map[$gid][] = $cid;
            }
        }
        foreach ($map as $gid => $cids) {
            $map[$gid] = array_values(array_unique($cids));
        }
        return $map;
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
            return null;
        }
        $extract = static function (string $name, string $src): ?string {
            return preg_match("/define\s*\(\s*['\"]" . preg_quote($name, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m) ? $m[1] : null;
        };
        $dbName = $extract('DB_NAME', $content);
        $dbUser = $extract('DB_USER', $content);
        $dbPass = $extract('DB_PASSWORD', $content);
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

        return compact('host', 'port', 'prefix') + [
            'database' => $dbName,
            'username' => $dbUser,
            'password' => $dbPass ?? '',
        ];
    }
}
