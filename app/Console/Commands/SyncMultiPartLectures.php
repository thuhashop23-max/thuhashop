<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Lesson;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;

class SyncMultiPartLectures extends Command
{
    protected $signature = 'sync:multipart-lectures
                            {--wp-config=/home/u825551938/domains/thuhashop.com/public_html/beta/wp-config.php : Path to beta WordPress wp-config.php (STRICTLY READ-ONLY)}
                            {--apply : Actually insert missing Part 2/3/... lessons into live Laravel DB (non-destructive)}
                            {--course= : Optional Laravel course ID or slug filter to sync a single course}
                            {--sleep-ms=20 : Milliseconds pause between courses to keep server load minimal}
                            {--report= : Optional JSON report filename inside storage/logs}';

    protected $description = 'Safely find and append missing Part 2, Part 3, ... videos from beta WordPress LearnDash lessons/topics into live Laravel courses without touching or deleting existing lessons.';

    public function handle(): int
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $wpConfig = (string) $this->option('wp-config');
        $apply = (bool) $this->option('apply');
        $courseFilter = trim((string) ($this->option('course') ?? ''));
        $sleepUs = max(0, (int) $this->option('sleep-ms')) * 1000;

        $conn = $this->parseWpConfig($wpConfig);
        if (! $conn) {
            return self::INVALID;
        }

        $prefix = $conn['prefix'];
        if (! preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
            $this->error('Invalid WordPress table prefix.');
            return self::FAILURE;
        }

        try {
            $dsn = "mysql:host={$conn['host']};port={$conn['port']};dbname={$conn['database']};charset=utf8mb4";
            $pdo = new PDO($dsn, $conn['username'], $conn['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            // Strictly read-only session on beta WordPress DB — zero writes, zero locks
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        } catch (\Throwable $e) {
            $this->error('Beta DB connection failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $postsT = "`{$prefix}posts`";
        $metaT = "`{$prefix}postmeta`";

        $this->info('Connected READ-ONLY to beta DB [' . $conn['database'] . '] (prefix: ' . $prefix . ').');
        $this->info($apply ? 'MODE: APPLY (non-destructive append only)' : 'MODE: DRY-RUN INSPECT (zero writes to live DB)');

        // Load published LearnDash courses from beta
        $wpCourses = $pdo->query(
            "SELECT ID, post_title, post_name
             FROM {$postsT}
             WHERE post_type = 'sfwd-courses' AND post_status IN ('publish', 'private')
             ORDER BY menu_order ASC, ID ASC"
        )->fetchAll();

        // Preload Laravel courses indexed by slug and normalized title
        $laravelCourses = Course::withTrashed()->get();
        $bySlug = [];
        $byTitle = [];
        foreach ($laravelCourses as $lc) {
            if ($lc->slug) {
                $bySlug[mb_strtolower(trim($lc->slug))] = $lc;
            }
            if ($lc->title) {
                $byTitle[mb_strtolower(trim($lc->title))] = $lc;
            }
        }

        $coursesScanned = 0;
        $coursesMatched = 0;
        $multiVideoWpItems = 0;
        $totalMissingParts = 0;
        $totalInserted = 0;
        $skippedAlreadyExists = 0;
        $unmatchedItems = [];
        $plannedAdditions = [];
        $backupCreatedIds = [];
        $coursesModified = [];

        foreach ($wpCourses as $wc) {
            $coursesScanned++;
            $wpCourseId = (int) $wc['ID'];
            $wpTitle = html_entity_decode(trim((string) $wc['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $wpSlug = Str::slug(urldecode((string) $wc['post_name'])) ?: Str::slug($wpTitle);

            $course = $bySlug[mb_strtolower($wpSlug)]
                ?? $bySlug[mb_strtolower(trim((string) $wc['post_name']))]
                ?? $byTitle[mb_strtolower($wpTitle)]
                ?? null;

            if (! $course) {
                continue;
            }

            if ($courseFilter !== '') {
                $matchFilter = ((string) $course->id === $courseFilter) || (mb_strtolower($course->slug) === mb_strtolower($courseFilter));
                if (! $matchFilter) {
                    continue;
                }
            }

            $coursesMatched++;

            // Collect ordered lesson/topic IDs for this WP course
            $courseMeta = $this->fetchSinglePostMeta($pdo, $metaT, $wpCourseId, ['ld_course_steps']);
            $itemIds = [];

            if (! empty($courseMeta['ld_course_steps'])) {
                $steps = $this->safeUnserialize($courseMeta['ld_course_steps']);
                if (is_array($steps)) {
                    $hLessons = $steps['steps']['h']['sfwd-lessons'] ?? $steps['h']['sfwd-lessons'] ?? null;
                    if (is_array($hLessons)) {
                        foreach ($hLessons as $lid => $lData) {
                            $lidInt = (int) $lid;
                            if ($lidInt > 0) {
                                $itemIds[] = $lidInt;
                                if (is_array($lData) && ! empty($lData['sfwd-topic']) && is_array($lData['sfwd-topic'])) {
                                    foreach (array_keys($lData['sfwd-topic']) as $tid) {
                                        if ((int) $tid > 0) {
                                            $itemIds[] = (int) $tid;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Also grab any lessons/topics linked via course_id / ld_course_{id}
            $stmt = $pdo->prepare(
                "SELECT DISTINCT p.ID
                 FROM {$postsT} p
                 INNER JOIN {$metaT} pm ON pm.post_id = p.ID
                 WHERE p.post_type IN ('sfwd-lessons', 'sfwd-topic')
                   AND p.post_status IN ('publish', 'private')
                   AND ((pm.meta_key = 'course_id' AND pm.meta_value = ?) OR pm.meta_key = ?)
                 ORDER BY p.menu_order ASC, p.ID ASC"
            );
            $stmt->execute([(string) $wpCourseId, "ld_course_{$wpCourseId}"]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $extraId) {
                $eid = (int) $extraId;
                if ($eid > 0 && ! in_array($eid, $itemIds, true)) {
                    $itemIds[] = $eid;
                }
            }

            if (empty($itemIds)) {
                continue;
            }

            $itemIds = array_values(array_unique($itemIds));
            $idCsv = implode(',', array_map('intval', $itemIds));

            $itemRows = $pdo->query(
                "SELECT ID, post_type, post_title, post_name, post_content, post_status
                 FROM {$postsT}
                 WHERE ID IN ({$idCsv}) AND post_status IN ('publish', 'private')"
            )->fetchAll();

            $itemsById = [];
            foreach ($itemRows as $ir) {
                $itemsById[(int) $ir['ID']] = $ir;
            }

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

            // Load existing lessons for this Laravel course once
            $existingLessons = Lesson::where('course_id', $course->id)
                ->orderBy('section_id')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $existingVideoUrls = [];
            $existingByNormVideo = [];
            $existingByTitle = [];
            foreach ($existingLessons as $el) {
                $norm = $this->normalizeVideoUrl((string) ($el->video_url ?? ''));
                if ($norm) {
                    $existingVideoUrls[$norm] = true;
                    $existingByNormVideo[$norm] = $el;
                }
                $tk = mb_strtolower(trim((string) $el->title));
                if ($tk !== '') {
                    $existingByTitle[$tk][] = $el;
                }
            }

            foreach ($itemIds as $itemId) {
                $post = $itemsById[$itemId] ?? null;
                if (! $post) {
                    continue;
                }

                $meta = $itemMetaById[$itemId] ?? [];
                $metaField = $post['post_type'] === 'sfwd-topic'
                    ? 'sfwd-topic_lesson_video_url'
                    : 'sfwd-lessons_lesson_video_url';
                $ldMetaRaw = $meta['_' . $post['post_type']] ?? '';

                $videos = $this->extractAllVideoUrls(
                    $ldMetaRaw,
                    (string) $post['post_content'],
                    $metaField,
                    $meta['_elementor_data'] ?? ''
                );

                if (count($videos) < 2) {
                    continue;
                }

                $multiVideoWpItems++;
                $wpItemTitle = html_entity_decode(trim((string) $post['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?: "Lesson #{$itemId}";

                // Find existing Part 1 lesson in this Laravel course
                $part1Lesson = $existingByNormVideo[$videos[0]] ?? null;
                if (! $part1Lesson) {
                    $titleCandidates = $existingByTitle[mb_strtolower($wpItemTitle)] ?? [];
                    if (! empty($titleCandidates)) {
                        $part1Lesson = $titleCandidates[0];
                    }
                }
                if (! $part1Lesson) {
                    // Fallback: match truncated title (250 chars) or any video already present in this group
                    foreach ($videos as $vUrl) {
                        if (isset($existingByNormVideo[$vUrl])) {
                            $part1Lesson = $existingByNormVideo[$vUrl];
                            break;
                        }
                    }
                }

                if (! $part1Lesson) {
                    $unmatchedItems[] = [
                        'course_id' => $course->id,
                        'course_title' => $course->title,
                        'wp_post_id' => $itemId,
                        'wp_post_type' => $post['post_type'],
                        'wp_title' => $wpItemTitle,
                        'video_count' => count($videos),
                        'videos' => $videos,
                    ];
                    continue;
                }

                // Collect missing parts (index 1, 2, 3...)
                $missingParts = [];
                foreach ($videos as $idx => $vUrl) {
                    if ($idx === 0) {
                        continue;
                    }
                    if (isset($existingVideoUrls[$vUrl])) {
                        $skippedAlreadyExists++;
                        continue;
                    }
                    $partNum = $idx + 1;
                    $partTitle = $this->buildPartTitle($wpItemTitle, $partNum);
                    $missingParts[] = [
                        'part' => $partNum,
                        'title' => $partTitle,
                        'video_url' => $vUrl,
                    ];
                }

                if (empty($missingParts)) {
                    continue;
                }

                $totalMissingParts += count($missingParts);

                $entry = [
                    'course_id' => $course->id,
                    'course_slug' => $course->slug,
                    'course_title' => $course->title,
                    'wp_post_id' => $itemId,
                    'wp_post_type' => $post['post_type'],
                    'wp_title' => $wpItemTitle,
                    'part1_lesson_id' => $part1Lesson->id,
                    'part1_title' => $part1Lesson->title,
                    'part1_section_id' => $part1Lesson->section_id,
                    'part1_video_url' => $part1Lesson->video_url,
                    'total_wp_videos' => count($videos),
                    'missing_parts' => $missingParts,
                ];
                $plannedAdditions[] = $entry;

                if ($apply) {
                    DB::transaction(function () use (
                        $course,
                        $part1Lesson,
                        $missingParts,
                        $itemId,
                        &$totalInserted,
                        &$existingVideoUrls,
                        &$backupCreatedIds,
                        &$coursesModified
                    ): void {
                        $addCount = count($missingParts);
                        $sectionId = $part1Lesson->section_id;
                        $anchorSort = (int) $part1Lesson->sort_order;

                        // Shift subsequent lessons in the SAME section down so Part 2/3 sit right after Part 1
                        if ($sectionId) {
                            Lesson::where('section_id', $sectionId)
                                ->where('sort_order', '>', $anchorSort)
                                ->increment('sort_order', $addCount);
                        } else {
                            Lesson::where('course_id', $course->id)
                                ->whereNull('section_id')
                                ->where('sort_order', '>', $anchorSort)
                                ->increment('sort_order', $addCount);
                        }

                        $nextSort = $anchorSort;
                        foreach ($missingParts as $mp) {
                            $nextSort++;
                            $baseSlug = Str::slug($mp['title']) ?: "lesson-{$itemId}-part-{$mp['part']}";
                            $slug = mb_substr($baseSlug, 0, 230) . '-p' . $mp['part'] . '-' . $itemId;

                            $newLesson = Lesson::create([
                                'course_id' => $course->id,
                                'section_id' => $sectionId,
                                'title' => mb_substr($mp['title'], 0, 250),
                                'slug' => mb_substr($slug, 0, 240),
                                'content' => null,
                                'video_url' => $mp['video_url'],
                                'duration_minutes' => 0,
                                'is_preview' => (bool) $part1Lesson->is_preview,
                                'status' => 'published',
                                'sort_order' => $nextSort,
                            ]);

                            $existingVideoUrls[$mp['video_url']] = true;
                            $backupCreatedIds[] = [
                                'lesson_id' => $newLesson->id,
                                'course_id' => $course->id,
                                'section_id' => $sectionId,
                                'part1_lesson_id' => $part1Lesson->id,
                                'title' => $newLesson->title,
                                'video_url' => $newLesson->video_url,
                                'sort_order' => $newLesson->sort_order,
                            ];
                            $coursesModified[$course->id] = true;
                            $totalInserted++;
                        }
                    });
                } else {
                    // Mark as seen in dry-run too so duplicate WP references don't double count
                    foreach ($missingParts as $mp) {
                        $existingVideoUrls[$mp['video_url']] = true;
                    }
                }
            }

            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
        }

        if ($apply && $totalInserted > 0) {
            Cache::increment('public_courses_cache_version');
            Cache::forget('public_categories_with_counts_v1');
        }

        $report = [
            'mode' => $apply ? 'apply' : 'dry_run',
            'timestamp' => now()->toIso8601String(),
            'summary' => [
                'wp_courses_scanned' => $coursesScanned,
                'laravel_courses_matched' => $coursesMatched,
                'multi_video_wp_items' => $multiVideoWpItems,
                'missing_parts_found' => $totalMissingParts,
                'skipped_already_exists' => $skippedAlreadyExists,
                'lessons_inserted' => $totalInserted,
                'courses_modified' => count($coursesModified),
                'unmatched_multi_video_items' => count($unmatchedItems),
            ],
            'planned_or_applied' => $plannedAdditions,
            'unmatched_items' => $unmatchedItems,
            'created_lessons_backup' => $backupCreatedIds,
        ];

        $reportName = trim((string) ($this->option('report') ?? ''));
        if ($reportName === '') {
            $reportName = $apply
                ? 'multipart-sync-applied-' . date('Ymd_His') . '.json'
                : 'multipart-sync-audit.json';
        }
        $reportPath = storage_path('logs/' . basename($reportName));
        @file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $this->newLine();
        $this->info('=== Multi-Part Lectures Summary ===');
        foreach ($report['summary'] as $k => $v) {
            $this->line(" - {$k}: {$v}");
        }
        $this->info("Report saved to: {$reportPath}");

        return self::SUCCESS;
    }

    /**
     * Extract ALL unique normalized video URLs in exact appearance order.
     *
     * @return array<int, string>
     */
    protected function extractAllVideoUrls(
        string $serializedMeta,
        string $postContent,
        string $metaField,
        string $elementorData = ''
    ): array {
        $urls = [];
        $seen = [];

        $addUrl = function (string $raw) use (&$urls, &$seen): void {
            $norm = $this->normalizeVideoUrl($raw);
            if ($norm && ! isset($seen[$norm])) {
                $seen[$norm] = true;
                $urls[] = $norm;
            }
        };

        // 1. LearnDash video progression meta field first
        if ($serializedMeta !== '') {
            $arr = $this->safeUnserialize($serializedMeta);
            if (is_array($arr) && ! empty($arr[$metaField]) && is_string($arr[$metaField])) {
                $addUrl($arr[$metaField]);
            }
        }

        // 2. Scan post_content and _elementor_data for ALL video URLs
        $sources = [$postContent];
        if ($elementorData !== '') {
            $sources[] = str_replace('\/', '/', $elementorData);
        }

        $videoPattern = '/https?:\/\/(?:www\.|m\.)?(?:'
            . 'youtube\.com\/(?:watch\?[^\s"\'<>\\\]*v=[A-Za-z0-9_-]{11}[^\s"\'<>\\\]*|embed\/[A-Za-z0-9_-]{11}[^\s"\'<>\\\]*|live\/[A-Za-z0-9_-]{11}[^\s"\'<>\\\]*|shorts\/[A-Za-z0-9_-]{11}[^\s"\'<>\\\]*)'
            . '|youtube-nocookie\.com\/embed\/[A-Za-z0-9_-]{11}[^\s"\'<>\\\]*'
            . '|youtu\.be\/[A-Za-z0-9_-]{11}[^\s"\'<>\\\]*'
            . '|player\.vimeo\.com\/video\/\d+[^\s"\'<>\\\]*'
            . '|vimeo\.com\/\d+[^\s"\'<>\\\]*'
            . '|iframe\.mediadelivery\.net\/(?:embed|play)\/[^\s"\'<>\\\]+'
            . '|player\.mediadelivery\.net\/(?:embed|play)\/[^\s"\'<>\\\]+'
            . '|[^\s"\'<>\\\]+\.(?:mp4|m3u8)(?:\?[^\s"\'<>\\\]*)?'
            . ')/i';

        foreach ($sources as $src) {
            if (trim($src) === '') {
                continue;
            }
            $decoded = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match_all($videoPattern, $decoded, $matches)) {
                foreach ($matches[0] as $raw) {
                    $addUrl($raw);
                }
            }
        }

        return $urls;
    }

    protected function normalizeVideoUrl(string $rawUrl): ?string
    {
        $url = trim(html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $url = rtrim($url, '.,;)\'"\\');
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        // Normalize YouTube live / nocookie / embed / shorts to standard watch URL
        if (preg_match('/(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#]*&)?v=|embed\/|live\/|shorts\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/i', $url, $m)) {
            return 'https://www.youtube.com/watch?v=' . $m[1];
        }

        // Normalize player.vimeo.com/video/123456 -> https://vimeo.com/123456 (preserving ?h= privacy hash)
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

    protected function buildPartTitle(string $baseTitle, int $partNum): string
    {
        $clean = trim($baseTitle);

        // If title already contains "Part 1" or "পার্ট ১" or "পর্ব ১", replace with the new part number
        if (preg_match('/\b(part|পর্ব|পার্ট)\s*[-–:]?\s*(1|১)\b/iu', $clean)) {
            $replaced = preg_replace(
                '/\b(part|পর্ব|পার্ট)(\s*[-–:]?\s*)(1|১)\b/iu',
                '${1}${2}' . $partNum,
                $clean,
                1
            );
            if (is_string($replaced) && $replaced !== $clean) {
                return $replaced;
            }
        }

        return "{$clean} - Part {$partNum}";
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

    protected function safeUnserialize(string $data): mixed
    {
        $trimmed = trim($data);
        if ($trimmed === '') {
            return null;
        }
        try {
            return @unserialize($trimmed, ['allowed_classes' => false]);
        } catch (\Throwable) {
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
