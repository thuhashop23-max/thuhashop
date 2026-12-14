<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;

class MigrateLearnDashExams extends Command
{
    protected $signature = 'migrate:learndash-exams
                            {--wp-config= : Path to WordPress wp-config.php (read-only)}
                            {--wp-root=/home/u825551938/domains/thuhashop.com/public_html : Source WordPress root path for local read-only image copy}
                            {--inspect : Read-only audit of LearnDash ProQuiz tables, question types, negative marking, and image patterns}
                            {--sleep-ms=15 : Pause in milliseconds between quizzes to protect live site}
                            {--limit=0 : Optional max quizzes to process in this run (0 = all)}';

    protected $description = 'Safely migrate all LearnDash ProQuiz MCQ exams, questions, course links, and local images (read-only on source)';

    private string $wpRoot = '';
    private string $destMediaRoot = '';
    private int $imagesCopied = 0;
    private int $imagesReused = 0;
    private int $imagesMissing = 0;
    /** @var array<string, string> */
    private array $imageUrlCache = [];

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

        if ($this->option('inspect')) {
            return $this->inspectProQuiz($pdo, $prefix);
        }

        return $this->migrateAllExams($pdo, $prefix);
    }

    protected function migrateAllExams(PDO $pdo, string $prefix): int
    {
        $postsT = "`{$prefix}posts`";
        $metaT = "`{$prefix}postmeta`";
        $masterT = "`{$prefix}learndash_pro_quiz_master`";
        $questionT = "`{$prefix}learndash_pro_quiz_question`";

        $this->wpRoot = rtrim((string) $this->option('wp-root'), '/');
        $this->destMediaRoot = storage_path('app/public/exam-media');
        if (! is_dir($this->destMediaRoot)) {
            @mkdir($this->destMediaRoot, 0755, true);
        }

        $logPath = storage_path('logs/exam-migration.log');
        $log = static function (string $msg) use ($logPath): void {
            @file_put_contents($logPath, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
        };
        $log('--- Starting LearnDash MCQ Exam Migration (read-only on source) ---');

        ExamQuestion::ensureMeritSchema();

        $creatorId = User::where('role', User::ROLE_ADMIN)->value('id')
            ?? User::where('role', User::ROLE_TEACHER)->value('id')
            ?? User::value('id');

        // 1. Build WP Course ID -> Laravel Course ID map (matching already-migrated courses)
        $wpToLaravelCourse = $this->buildCourseMap($pdo, $postsT);
        $log('Mapped WP courses to Laravel courses: ' . count($wpToLaravelCourse));

        // 2. Also scan ld_course_steps on published sfwd-courses to discover every quiz -> course link
        $quizToWpCourses = $this->buildQuizCourseLinksFromSteps($pdo, $postsT, $metaT);

        // 3. Load all ProQuiz master rows into memory (~2197 tiny rows)
        $proMasters = [];
        foreach ($pdo->query("SELECT id, name, text, time_limit, question_random, answer_random, quiz_run_once FROM {$masterT}")->fetchAll() as $m) {
            $proMasters[(int) $m['id']] = $m;
        }

        // 4. Load all published sfwd-quiz posts (1711 rows)
        $wpQuizzes = $pdo->query(
            "SELECT ID, post_title, post_name, post_content, post_excerpt, menu_order, post_date
             FROM {$postsT}
             WHERE post_type = 'sfwd-quiz' AND post_status = 'publish'
             ORDER BY ID ASC"
        )->fetchAll();

        $totalQuizzes = count($wpQuizzes);
        $log("Loaded {$totalQuizzes} published LearnDash quizzes.");

        // Preload existing migrated exam slugs for fast resumability
        $existingExamsBySlug = [];
        foreach (DB::table('exams')->select('id', 'slug')->cursor() as $ex) {
            $existingExamsBySlug[$ex->slug] = (int) $ex->id;
        }
        $examsWithQuestions = [];
        foreach (DB::table('exam_questions')->select('exam_id')->distinct()->pluck('exam_id') as $eid) {
            $examsWithQuestions[(int) $eid] = true;
        }

        $sleepUs = max(0, (int) $this->option('sleep-ms')) * 1000;
        $limit = max(0, (int) $this->option('limit'));

        $examsCreated = 0;
        $examsSkipped = 0;
        $examsEmpty = 0;
        $questionsImported = 0;
        $courseLinksSynced = 0;
        $processed = 0;

        $metaStmt = $pdo->prepare(
            "SELECT meta_key, meta_value FROM {$metaT}
             WHERE post_id = ?
               AND (meta_key IN ('_sfwd-quiz', 'quiz_pro_id', 'ld_quiz_questions', 'course_id') OR meta_key LIKE 'ld_course_%')"
        );

        $qByQuizStmt = $pdo->prepare(
            "SELECT id, quiz_id, sort, title, points, question, correct_msg, incorrect_msg, answer_type, answer_data
             FROM {$questionT}
             WHERE quiz_id = ? AND online = 1
             ORDER BY sort ASC, id ASC"
        );

        foreach ($wpQuizzes as $qz) {
            if ($limit > 0 && $processed >= $limit) {
                break;
            }
            $processed++;

            $wpQuizId = (int) $qz['ID'];
            $title = html_entity_decode(trim((string) $qz['post_title']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($title === '') {
                $title = "Exam #{$wpQuizId}";
            }

            $baseSlug = Str::slug(urldecode((string) $qz['post_name'])) ?: Str::slug($title) ?: 'exam';
            $slug = mb_substr($baseSlug, 0, 200) . "-ld{$wpQuizId}";

            // Resumable check: if already imported WITH questions, skip cleanly
            if (isset($existingExamsBySlug[$slug]) && isset($examsWithQuestions[$existingExamsBySlug[$slug]])) {
                $examsSkipped++;
                continue;
            }

            // Read quiz postmeta (indexed on post_id)
            $metaStmt->execute([$wpQuizId]);
            $qMeta = [];
            $metaCourseIds = [];
            while ($mr = $metaStmt->fetch()) {
                $mk = (string) $mr['meta_key'];
                $mv = (string) $mr['meta_value'];
                if ($mk === 'course_id' && ctype_digit($mv) && (int) $mv > 0) {
                    $metaCourseIds[] = (int) $mv;
                } elseif (preg_match('/^ld_course_(\d+)$/', $mk, $cm)) {
                    $metaCourseIds[] = (int) $cm[1];
                } elseif (! isset($qMeta[$mk])) {
                    $qMeta[$mk] = $mv;
                }
            }

            $sfwdQuiz = ! empty($qMeta['_sfwd-quiz']) ? $this->safeUnserialize($qMeta['_sfwd-quiz']) : [];
            if (! is_array($sfwdQuiz)) {
                $sfwdQuiz = [];
            }

            $proQuizId = 0;
            if (! empty($qMeta['quiz_pro_id']) && ctype_digit($qMeta['quiz_pro_id'])) {
                $proQuizId = (int) $qMeta['quiz_pro_id'];
            } elseif (! empty($sfwdQuiz['sfwd-quiz_quiz_pro']) && is_numeric($sfwdQuiz['sfwd-quiz_quiz_pro'])) {
                $proQuizId = (int) $sfwdQuiz['sfwd-quiz_quiz_pro'];
            }

            // Determine ordered ProQuiz question IDs from ld_quiz_questions if present
            $orderedProQIds = [];
            if (! empty($qMeta['ld_quiz_questions'])) {
                $ldQMap = $this->safeUnserialize($qMeta['ld_quiz_questions']);
                if (is_array($ldQMap)) {
                    foreach ($ldQMap as $wpQId => $proQId) {
                        if (is_numeric($proQId) && (int) $proQId > 0) {
                            $orderedProQIds[] = (int) $proQId;
                        }
                    }
                }
            }

            $questionRows = [];
            if (! empty($orderedProQIds)) {
                $uniqueIds = array_values(array_unique($orderedProQIds));
                $inCsv = implode(',', $uniqueIds);
                $fetched = $pdo->query(
                    "SELECT id, quiz_id, sort, title, points, question, correct_msg, incorrect_msg, answer_type, answer_data
                     FROM {$questionT}
                     WHERE id IN ({$inCsv}) AND online = 1"
                )->fetchAll();
                $byId = [];
                foreach ($fetched as $f) {
                    $byId[(int) $f['id']] = $f;
                }
                foreach ($uniqueIds as $pqid) {
                    if (isset($byId[$pqid])) {
                        $questionRows[] = $byId[$pqid];
                    }
                }
            }

            if (empty($questionRows) && $proQuizId > 0) {
                $qByQuizStmt->execute([$proQuizId]);
                $questionRows = $qByQuizStmt->fetchAll();
            }

            if (empty($questionRows)) {
                $examsEmpty++;
                continue;
            }

            // Resolve linked Laravel courses
            $wpCourseIds = array_unique(array_merge($quizToWpCourses[$wpQuizId] ?? [], $metaCourseIds));
            $laravelCourseIds = [];
            foreach ($wpCourseIds as $wcid) {
                if (isset($wpToLaravelCourse[$wcid])) {
                    $laravelCourseIds[] = $wpToLaravelCourse[$wcid];
                }
            }
            $laravelCourseIds = array_values(array_unique($laravelCourseIds));
            $primaryCourseId = $laravelCourseIds[0] ?? null;

            // Extract quiz settings
            $master = $proMasters[$proQuizId] ?? [];
            $timeSec = 0;
            if (! empty($sfwdQuiz['sfwd-quiz_timeLimit']) && is_numeric($sfwdQuiz['sfwd-quiz_timeLimit'])) {
                $timeSec = (int) $sfwdQuiz['sfwd-quiz_timeLimit'];
            } elseif (! empty($master['time_limit'])) {
                $timeSec = (int) $master['time_limit'];
            }
            $durationMinutes = $timeSec > 0 ? max(1, (int) ceil($timeSec / 60)) : 30;
            $passPercent = isset($sfwdQuiz['sfwd-quiz_passingpercentage']) && is_numeric($sfwdQuiz['sfwd-quiz_passingpercentage'])
                ? (float) $sfwdQuiz['sfwd-quiz_passingpercentage']
                : 40.0;
            $randomQuestions = ! empty($sfwdQuiz['sfwd-quiz_questionRandom']) || ! empty($master['question_random']);
            $randomOptions = ! empty($master['answer_random']);

            $description = trim(strip_tags(html_entity_decode((string) ($qz['post_content'] ?: ($master['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($description !== '') {
                $description = Str::limit(preg_replace('/\s+/', ' ', $description) ?? '', 1000);
            } else {
                $description = null;
            }

            // Prepare questions & copy any referenced WP images locally
            $now = now()->toDateTimeString();
            $insertQuestions = [];
            $totalMarks = 0.0;
            $order = 0;

            foreach ($questionRows as $qr) {
                $parsed = $this->parseProQuizQuestion($qr);
                if (! $parsed) {
                    continue;
                }
                $order++;
                $totalMarks += $parsed['marks'];
                $insertQuestions[] = [
                    'exam_id' => 0, // filled right after exam creation
                    'question_text' => $parsed['question_text'],
                    'question_type' => $parsed['question_type'],
                    'marks' => $parsed['marks'],
                    'negative_marks' => 0.0,
                    'is_advanced' => false,
                    'attachment_url' => $parsed['attachment_url'],
                    'explanation' => $parsed['explanation'],
                    'order' => $order,
                    'options' => $parsed['options'] !== null ? json_encode($parsed['options'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    'correct_answers' => $parsed['correct_answers'] !== null ? json_encode($parsed['correct_answers'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (empty($insertQuestions)) {
                $examsEmpty++;
                continue;
            }

            $passMarks = round(($totalMarks * $passPercent) / 100, 2);

            // Create or reuse Exam row
            if (isset($existingExamsBySlug[$slug])) {
                $examId = $existingExamsBySlug[$slug];
                DB::table('exams')->where('id', $examId)->update([
                    'course_id' => $primaryCourseId,
                    'total_marks' => $totalMarks,
                    'pass_marks' => $passMarks,
                    'duration_minutes' => $durationMinutes,
                    'updated_at' => $now,
                ]);
            } else {
                $examId = (int) DB::table('exams')->insertGetId([
                    'course_id' => $primaryCourseId,
                    'created_by' => $creatorId,
                    'title' => mb_substr($title, 0, 250),
                    'slug' => $slug,
                    'description' => $description,
                    'exam_type' => Exam::TYPE_PRACTICE,
                    'total_marks' => $totalMarks,
                    'pass_marks' => $passMarks,
                    'has_negative_marking' => false,
                    'negative_marks' => 0.0,
                    'duration_minutes' => $durationMinutes,
                    'status' => Exam::STATUS_PUBLISHED,
                    'one_attempt_only' => false,
                    'require_phone_verification' => false,
                    'randomize_questions' => $randomQuestions,
                    'randomize_options' => $randomOptions,
                    'enforce_single_device' => false,
                    'detect_tab_switching' => false,
                    'max_tab_switches' => 3,
                    'require_admin_verification' => false,
                    'created_at' => $this->sanitizeTimestamp($qz['post_date'] ?? null, $now),
                    'updated_at' => $now,
                ]);
                $existingExamsBySlug[$slug] = $examId;
                $examsCreated++;
            }

            // Bulk insert questions in 200-row sub-chunks
            foreach (array_chunk($insertQuestions, 200) as $qChunk) {
                foreach ($qChunk as &$item) {
                    $item['exam_id'] = $examId;
                }
                unset($item);
                DB::table('exam_questions')->insert($qChunk);
                $questionsImported += count($qChunk);
            }
            $examsWithQuestions[$examId] = true;

            // Sync course_exams pivot for every linked course
            foreach ($laravelCourseIds as $idx => $lcid) {
                DB::table('course_exams')->updateOrInsert(
                    ['course_id' => $lcid, 'exam_id' => $examId],
                    ['order' => $idx + 1, 'created_at' => $now, 'updated_at' => $now]
                );
                $courseLinksSynced++;
            }

            if ($processed % 150 === 0) {
                $log("Progress: {$processed}/{$totalQuizzes} quizzes | created={$examsCreated}, questions={$questionsImported}, imgs_copied={$this->imagesCopied}, imgs_reused={$this->imagesReused}");
            }

            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
        }

        $totalExamsNow = DB::table('exams')->count();
        $totalQuestionsNow = DB::table('exam_questions')->count();

        $summary = [
            'LearnDash MCQ exam migration completed safely (read-only on source)!',
            "Quizzes processed: {$processed}/{$totalQuizzes}",
            "Exams newly created: {$examsCreated}, skipped (already migrated): {$examsSkipped}, empty (0 questions): {$examsEmpty}",
            "Questions imported this run: {$questionsImported}",
            "Course-to-exam links synced: {$courseLinksSynced}",
            "Exam images copied locally to /storage/exam-media/: {$this->imagesCopied} (reused existing: {$this->imagesReused}, missing on disk: {$this->imagesMissing})",
            "Total exams now in main.thuhashop.com: {$totalExamsNow}",
            "Total exam questions now in main.thuhashop.com: {$totalQuestionsNow}",
        ];

        foreach ($summary as $line) {
            $this->line($line);
            $log($line);
        }

        return Command::SUCCESS;
    }

    /**
     * Parse one wp_learndash_pro_quiz_question row, copying any local WP images to /storage/exam-media/.
     *
     * @param array<string, mixed> $qr
     * @return array{question_text:string,question_type:string,marks:float,attachment_url:?string,explanation:?string,options:?array,correct_answers:?array}|null
     */
    protected function parseProQuizQuestion(array $qr): ?array
    {
        $rawType = strtolower(trim((string) ($qr['answer_type'] ?? 'single')));
        $questionType = match ($rawType) {
            'multiple' => ExamQuestion::TYPE_MULTIPLE_CHOICE,
            'essay', 'free_answer' => ExamQuestion::TYPE_WRITTEN_PAPER,
            'cloze_answer' => ExamQuestion::TYPE_FILL_BLANKS,
            default => ExamQuestion::TYPE_SINGLE_CHOICE,
        };

        $questionHtml = $this->rewriteAndCopyImages((string) ($qr['question'] ?? ''));
        $questionHtml = $this->cleanHtml($questionHtml);

        if ($questionHtml === '') {
            $fallbackTitle = trim((string) ($qr['title'] ?? ''));
            if ($fallbackTitle === '') {
                return null;
            }
            $questionHtml = $fallbackTitle;
        }

        $marks = is_numeric($qr['points'] ?? null) ? (float) $qr['points'] : 1.0;
        if ($marks <= 0) {
            $marks = 1.0;
        } elseif ($marks > 999) {
            $marks = 999.0;
        }

        // Combine correct_msg / incorrect_msg for explanation
        $cm = trim($this->cleanHtml($this->rewriteAndCopyImages((string) ($qr['correct_msg'] ?? ''))));
        $im = trim($this->cleanHtml($this->rewriteAndCopyImages((string) ($qr['incorrect_msg'] ?? ''))));
        $explanation = null;
        if ($cm !== '' && $im !== '' && $cm !== $im) {
            $explanation = $cm . "\n" . $im;
        } elseif ($cm !== '') {
            $explanation = $cm;
        } elseif ($im !== '') {
            $explanation = $im;
        }

        // Parse serialized WpProQuiz_Model_AnswerTypes options
        $options = null;
        $correctAnswers = null;

        if ($questionType === ExamQuestion::TYPE_SINGLE_CHOICE || $questionType === ExamQuestion::TYPE_MULTIPLE_CHOICE) {
            $rawAns = $this->safeUnserialize((string) ($qr['answer_data'] ?? ''));
            if (! is_array($rawAns) || empty($rawAns)) {
                return null;
            }

            $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];
            $options = [];
            $correctAnswers = [];
            $idx = 0;

            foreach ($rawAns as $ansObj) {
                $props = is_object($ansObj) ? (array) $ansObj : (is_array($ansObj) ? $ansObj : []);
                $ansText = (string) ($props["\0*\0_answer"] ?? $props['_answer'] ?? $props['answer'] ?? '');
                $isCorrect = ! empty($props["\0*\0_correct"] ?? $props['_correct'] ?? $props['correct'] ?? false);

                $ansText = $this->cleanHtml($this->rewriteAndCopyImages($ansText));
                if ($ansText === '') {
                    continue;
                }

                $optId = $letters[$idx] ?? (string) ($idx + 1);
                $idx++;
                $options[] = [
                    'id' => $optId,
                    'text' => $ansText,
                ];
                if ($isCorrect) {
                    $correctAnswers[] = $optId;
                }
            }

            if (empty($options)) {
                return null;
            }
        }

        return [
            'question_text' => $questionHtml,
            'question_type' => $questionType,
            'marks' => $marks,
            'attachment_url' => null, // images are embedded directly with local /storage/exam-media/ URLs in exact position
            'explanation' => $explanation,
            'options' => $options,
            'correct_answers' => $correctAnswers,
        ];
    }

    /**
     * Find every <img> pointing to thuhashop.com/wp-content/uploads/..., copy the file locally from disk
     * into main/storage/app/public/exam-media/..., and rewrite src to /storage/exam-media/... (removing srcset).
     */
    protected function rewriteAndCopyImages(string $html): string
    {
        if ($html === '' || (! str_contains($html, '<img') && ! str_contains($html, 'wp-content/uploads'))) {
            return $html;
        }

        // Remove WordPress srcset and sizes attributes so browsers never request thuhashop.com
        $html = preg_replace('/\s+(?:srcset|sizes)=["\'][^"\']*["\']/i', '', $html) ?? $html;

        // Rewrite all img src attributes referencing wp-content/uploads
        $html = preg_replace_callback(
            '/<img\b([^>]*?)\bsrc=["\']([^"\']+)["\']([^>]*?)>/i',
            function (array $m): string {
                $before = $m[1];
                $src = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $after = $m[3];

                $localUrl = $this->copyWpUploadToLocal($src);
                if (! $localUrl) {
                    return $m[0];
                }

                // Ensure clean responsive styling on the img tag
                $attrs = trim($before . ' ' . $after);
                $attrs = preg_replace('/\bclass=["\'][^"\']*["\']/i', '', $attrs) ?? $attrs;
                return '<img src="' . htmlspecialchars($localUrl, ENT_QUOTES, 'UTF-8') . '" class="max-h-72 max-w-full rounded-lg my-2 object-contain inline-block" loading="lazy" ' . trim($attrs) . '>';
            },
            $html
        ) ?? $html;

        return $html;
    }

    protected function copyWpUploadToLocal(string $url): ?string
    {
        if (isset($this->imageUrlCache[$url])) {
            return $this->imageUrlCache[$url];
        }

        // Extract relative path under wp-content/uploads/
        if (! preg_match('#(?:https?://(?:www\.)?thuhashop\.com)?/wp-content/uploads/([^\s"\'?\#]+)#i', $url, $m)) {
            return null;
        }

        $relPath = ltrim(rawurldecode($m[1]), '/');
        // Prevent any directory traversal
        if (str_contains($relPath, '..')) {
            return null;
        }

        $srcFile = $this->wpRoot . '/wp-content/uploads/' . $relPath;

        // If resized thumbnail (e.g. -300x174.jpg) doesn't exist, try original image
        if (! is_file($srcFile)) {
            $origRel = preg_replace('/-\d+x\d+(?=\.[A-Za-z0-9]+$)/', '', $relPath);
            if ($origRel && $origRel !== $relPath && is_file($this->wpRoot . '/wp-content/uploads/' . $origRel)) {
                $relPath = $origRel;
                $srcFile = $this->wpRoot . '/wp-content/uploads/' . $relPath;
            } else {
                $this->imagesMissing++;
                return null;
            }
        }

        $destFile = $this->destMediaRoot . '/' . $relPath;
        $publicUrl = '/storage/exam-media/' . implode('/', array_map('rawurlencode', explode('/', $relPath)));

        if (is_file($destFile)) {
            $this->imagesReused++;
            $this->imageUrlCache[$url] = $publicUrl;
            return $publicUrl;
        }

        $destDir = dirname($destFile);
        if (! is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }

        if (@copy($srcFile, $destFile)) {
            $this->imagesCopied++;
            $this->imageUrlCache[$url] = $publicUrl;
            return $publicUrl;
        }

        $this->imagesMissing++;
        return null;
    }

    protected function cleanHtml(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        // Remove WordPress Gutenberg comments and dangerous script/style tags while keeping <img>, <sub>, <sup>, <b>, <i>, <br>, <p>, <table>, Math/LaTeX
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;
        $html = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html) ?? $html;
        return trim($html);
    }

    /**
     * @return array<int, int> [wp_course_id => laravel_course_id]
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
     * @return array<int, array<int, int>> [wp_quiz_id => [wp_course_id, ...]]
     */
    protected function buildQuizCourseLinksFromSteps(PDO $pdo, string $postsT, string $metaT): array
    {
        $map = [];
        $rows = $pdo->query(
            "SELECT pm.post_id AS course_id, pm.meta_value
             FROM {$metaT} pm
             INNER JOIN {$postsT} p ON p.ID = pm.post_id
             WHERE p.post_type = 'sfwd-courses' AND p.post_status = 'publish'
               AND pm.meta_key = 'ld_course_steps' AND pm.meta_value != ''"
        )->fetchAll();

        foreach ($rows as $r) {
            $cid = (int) $r['course_id'];
            $steps = $this->safeUnserialize((string) $r['meta_value']);
            if (! is_array($steps)) {
                continue;
            }
            $quizIds = $this->collectQuizIdsRecursive($steps);
            foreach ($quizIds as $qid) {
                $map[$qid][] = $cid;
            }
        }
        return $map;
    }

    /**
     * @param array<mixed> $node
     * @return array<int, int>
     */
    protected function collectQuizIdsRecursive(array $node): array
    {
        $ids = [];
        foreach ($node as $k => $v) {
            if ($k === 'sfwd-quiz' && is_array($v)) {
                foreach ($v as $qid => $sub) {
                    if (is_numeric($qid) && (int) $qid > 0) {
                        $ids[] = (int) $qid;
                    }
                    if (is_numeric($sub) && (int) $sub > 0) {
                        $ids[] = (int) $sub;
                    }
                }
            } elseif (is_array($v)) {
                foreach ($this->collectQuizIdsRecursive($v) as $found) {
                    $ids[] = $found;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    protected function inspectProQuiz(PDO $pdo, string $prefix): int
    {
        $questionT = "`{$prefix}learndash_pro_quiz_question`";
        $postsT = "`{$prefix}posts`";
        $pubQuizzes = (int) $pdo->query("SELECT COUNT(*) FROM {$postsT} WHERE post_type = 'sfwd-quiz' AND post_status = 'publish'")->fetchColumn();
        $onlineQs = (int) $pdo->query("SELECT COUNT(*) FROM {$questionT} WHERE online = 1")->fetchColumn();
        $this->info("Published quizzes: {$pubQuizzes}, Online questions: {$onlineQs}");
        $this->info('Current Laravel exams: ' . DB::table('exams')->count() . ', questions: ' . DB::table('exam_questions')->count());
        return Command::SUCCESS;
    }

    protected function sanitizeTimestamp(?string $ts, string $fallback): string
    {
        if (empty($ts) || str_starts_with($ts, '0000-00-00')) {
            return $fallback;
        }
        $parsed = strtotime($ts);
        return $parsed !== false ? date('Y-m-d H:i:s', $parsed) : $fallback;
    }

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
