<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;

class MigrateLearnDashExams extends Command
{
    protected $signature = 'migrate:learndash-exams
                            {--wp-config= : Path to WordPress wp-config.php (read-only)}
                            {--wp-root=/home/u825551938/domains/thuhashop.com/public_html : Source WordPress root path for local read-only image copy}
                            {--inspect : Read-only audit of LearnDash ProQuiz tables, question types, negative marking, and image patterns}
                            {--chunk=50 : Number of quizzes to process per batch}
                            {--sleep-ms=40 : Pause in milliseconds between batches to protect live site}';

    protected $description = 'Safely migrate all LearnDash ProQuiz MCQ exams, questions, course links, and local images (read-only on source)';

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
            // Strictly read-only session on source WordPress DB
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        } catch (\Throwable $e) {
            $this->error('Database connection failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        if ($this->option('inspect')) {
            return $this->inspectProQuiz($pdo, $prefix);
        }

        $this->warn('Run with --inspect first.');
        return Command::SUCCESS;
    }

    protected function inspectProQuiz(PDO $pdo, string $prefix): int
    {
        $tables = $pdo->query("SHOW TABLES LIKE '{$prefix}%quiz%'")->fetchAll(PDO::FETCH_COLUMN);
        $this->info('ProQuiz tables:');
        foreach ($tables as $t) {
            $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
            $this->line(" - {$t}: {$cnt} rows");
        }

        $postsT = "`{$prefix}posts`";
        $metaT = "`{$prefix}postmeta`";
        $masterT = "`{$prefix}learndash_pro_quiz_master`";
        $questionT = "`{$prefix}learndash_pro_quiz_question`";

        // Check published sfwd-quiz count and how many link to quiz_pro_id
        $pubQuizzes = (int) $pdo->query("SELECT COUNT(*) FROM {$postsT} WHERE post_type = 'sfwd-quiz' AND post_status = 'publish'")->fetchColumn();
        $this->line("Published sfwd-quiz posts: {$pubQuizzes}");

        // Answer types breakdown in pro_quiz_question
        $types = $pdo->query("SELECT answer_type, COUNT(*) AS cnt FROM {$questionT} WHERE online = 1 GROUP BY answer_type ORDER BY cnt DESC")->fetchAll();
        $this->info('Online question answer_types:');
        foreach ($types as $t) {
            $this->line(" - {$t['answer_type']}: {$t['cnt']}");
        }

        // Check how many questions/answers/explanations contain <img or wp-content/uploads
        $imgInQ = (int) $pdo->query("SELECT COUNT(*) FROM {$questionT} WHERE online = 1 AND (question LIKE '%<img%' OR answer_data LIKE '%<img%' OR correct_msg LIKE '%<img%' OR incorrect_msg LIKE '%<img%')")->fetchColumn();
        $this->info("Questions with <img> in question/options/explanation: {$imgInQ}");

        // Sample 3 questions WITH images
        $imgSamples = $pdo->query("SELECT id, quiz_id, answer_type, points, LEFT(question, 250) AS q, LEFT(correct_msg, 180) AS cm, LEFT(incorrect_msg, 180) AS im, LEFT(answer_data, 350) AS ad FROM {$questionT} WHERE online = 1 AND (question LIKE '%<img%' OR answer_data LIKE '%<img%' OR correct_msg LIKE '%<img%') ORDER BY id DESC LIMIT 3")->fetchAll();
        $this->info('Sample questions with images:');
        foreach ($imgSamples as $s) {
            $this->line(" [Q#{$s['id']} quiz={$s['quiz_id']} type={$s['answer_type']} pts={$s['points']}]");
            $this->line('   Q: ' . preg_replace('/\s+/', ' ', (string) $s['q']));
            $this->line('   CM: ' . preg_replace('/\s+/', ' ', (string) $s['cm']));
            $this->line('   IM: ' . preg_replace('/\s+/', ' ', (string) $s['im']));
            $this->line('   AD: ' . preg_replace('/\s+/', ' ', (string) $s['ad']));
        }

        // Check columns of pro_quiz_master and sample 3 quiz postmeta keys (e.g. negative marking)
        $cols = $pdo->query("SHOW COLUMNS FROM {$masterT}")->fetchAll(PDO::FETCH_COLUMN);
        $this->info('pro_quiz_master columns: ' . implode(', ', $cols));

        $sampleQuizIds = $pdo->query("SELECT ID FROM {$postsT} WHERE post_type = 'sfwd-quiz' AND post_status = 'publish' ORDER BY ID DESC LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
        if (! empty($sampleQuizIds)) {
            $in = implode(',', array_map('intval', $sampleQuizIds));
            $mkRows = $pdo->query("SELECT meta_key, COUNT(*) AS cnt FROM {$metaT} WHERE post_id IN ({$in}) GROUP BY meta_key ORDER BY cnt DESC LIMIT 20")->fetchAll();
            $this->info('Top meta_keys on latest 10 sfwd-quiz:');
            foreach ($mkRows as $mk) {
                $this->line(" - {$mk['meta_key']}: {$mk['cnt']}");
            }

            // Show sample _sfwd-quiz keys
            $sq = $pdo->query("SELECT post_id, meta_value FROM {$metaT} WHERE post_id IN ({$in}) AND meta_key = '_sfwd-quiz' LIMIT 2")->fetchAll();
            foreach ($sq as $row) {
                $arr = @unserialize((string) $row['meta_value'], ['allowed_classes' => false]);
                if (is_array($arr)) {
                    $nonEmpty = [];
                    foreach ($arr as $k => $v) {
                        if ($v !== '' && $v !== null && $v !== [] && $v !== '0' && $v !== 0) {
                            $nonEmpty[] = "{$k}=" . (is_scalar($v) ? mb_substr((string) $v, 0, 50) : gettype($v));
                        }
                    }
                    $this->line(" [Quiz #{$row['post_id']}] _sfwd-quiz: " . implode(', ', array_slice($nonEmpty, 0, 20)));
                }
            }
        }

        // Check negative marking meta keys across all quizzes
        $negKeys = $pdo->query("SELECT meta_key, COUNT(*) AS cnt FROM {$metaT} WHERE meta_key LIKE '%neg%' OR meta_key LIKE '%minus%' OR meta_key LIKE '%deduct%' GROUP BY meta_key ORDER BY cnt DESC LIMIT 15")->fetchAll();
        $this->info('Negative-marking related meta keys:');
        foreach ($negKeys as $nk) {
            $this->line(" - {$nk['meta_key']}: {$nk['cnt']}");
        }

        return Command::SUCCESS;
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
