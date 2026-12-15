<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ExamActivityLog extends Model
{
    public const SEVERITY_LOW = 'low';
    public const SEVERITY_MEDIUM = 'medium';
    public const SEVERITY_HIGH = 'high';
    public const SEVERITY_CRITICAL = 'critical';

    protected static bool $schemaEnsured = false;

    protected $fillable = [
        'exam_id',
        'submission_id',
        'user_id',
        'event_type',
        'severity',
        'details',
        'ip_address',
        'user_agent',
        'occurred_at',
    ];

    protected $casts = [
        'details' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(ExamSubmission::class, 'submission_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Self-healing schema check for all anti-cheating & proctoring columns/tables.
     */
    public static function ensureAntiCheatingSchema(): void
    {
        if (static::$schemaEnsured || \Illuminate\Support\Facades\Cache::has('schema_checked_anticheat_v1')) {
            static::$schemaEnsured = true;
            return;
        }

        try {
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'phone_verified_at')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->timestamp('phone_verified_at')->nullable()->after('phone');
                });
            }

            if (Schema::hasTable('exams')) {
                $examCols = [
                    'one_attempt_only' => fn (Blueprint $t) => $t->boolean('one_attempt_only')->default(false),
                    'require_phone_verification' => fn (Blueprint $t) => $t->boolean('require_phone_verification')->default(false),
                    'randomize_questions' => fn (Blueprint $t) => $t->boolean('randomize_questions')->default(true),
                    'randomize_options' => fn (Blueprint $t) => $t->boolean('randomize_options')->default(true),
                    'enforce_single_device' => fn (Blueprint $t) => $t->boolean('enforce_single_device')->default(true),
                    'detect_tab_switching' => fn (Blueprint $t) => $t->boolean('detect_tab_switching')->default(true),
                    'max_tab_switches' => fn (Blueprint $t) => $t->unsignedInteger('max_tab_switches')->default(3),
                    'require_admin_verification' => fn (Blueprint $t) => $t->boolean('require_admin_verification')->default(false),
                ];

                foreach ($examCols as $col => $adder) {
                    if (! Schema::hasColumn('exams', $col)) {
                        Schema::table('exams', function (Blueprint $table) use ($adder) {
                            $adder($table);
                        });
                    }
                }
            }

            if (Schema::hasTable('exam_submissions')) {
                $subCols = [
                    'expires_at' => fn (Blueprint $t) => $t->timestamp('expires_at')->nullable(),
                    'question_order' => fn (Blueprint $t) => $t->json('question_order')->nullable(),
                    'option_orders' => fn (Blueprint $t) => $t->json('option_orders')->nullable(),
                    'draft_answers' => fn (Blueprint $t) => $t->json('draft_answers')->nullable(),
                    'auto_submitted' => fn (Blueprint $t) => $t->boolean('auto_submitted')->default(false),
                    'auto_submit_reason' => fn (Blueprint $t) => $t->string('auto_submit_reason', 60)->nullable(),
                    'exam_session_token' => fn (Blueprint $t) => $t->string('exam_session_token', 64)->nullable(),
                    'start_ip' => fn (Blueprint $t) => $t->string('start_ip', 45)->nullable(),
                    'start_user_agent' => fn (Blueprint $t) => $t->string('start_user_agent', 500)->nullable(),
                    'tab_switch_count' => fn (Blueprint $t) => $t->unsignedInteger('tab_switch_count')->default(0),
                    'suspicious_events_count' => fn (Blueprint $t) => $t->unsignedInteger('suspicious_events_count')->default(0),
                    'is_flagged_suspicious' => fn (Blueprint $t) => $t->boolean('is_flagged_suspicious')->default(false),
                    'verification_status' => fn (Blueprint $t) => $t->string('verification_status', 30)->default('pending'),
                    'verified_by' => fn (Blueprint $t) => $t->unsignedBigInteger('verified_by')->nullable(),
                    'verified_at' => fn (Blueprint $t) => $t->timestamp('verified_at')->nullable(),
                    'verification_notes' => fn (Blueprint $t) => $t->text('verification_notes')->nullable(),
                    'attempt_type' => fn (Blueprint $t) => $t->string('attempt_type', 20)->default('practice'),
                ];

                foreach ($subCols as $col => $adder) {
                    if (! Schema::hasColumn('exam_submissions', $col)) {
                        Schema::table('exam_submissions', function (Blueprint $table) use ($adder) {
                            $adder($table);
                        });
                    }
                }
            }

            if (! Schema::hasTable('exam_activity_logs')) {
                Schema::create('exam_activity_logs', function (Blueprint $table) {
                    $table->id();
                    $table->unsignedBigInteger('exam_id');
                    $table->unsignedBigInteger('submission_id');
                    $table->unsignedBigInteger('user_id');
                    $table->string('event_type', 60);
                    $table->string('severity', 20)->default('medium');
                    $table->json('details')->nullable();
                    $table->string('ip_address', 45)->nullable();
                    $table->string('user_agent', 500)->nullable();
                    $table->timestamp('occurred_at')->useCurrent();
                    $table->timestamps();
                });
            }

            // One-time self-healing backfill for practice exams created under legacy default(true)
            $migrationName = '2026_12_06_000001_allow_retake_for_practice_exams';
            if (
                Schema::hasTable('migrations')
                && Schema::hasTable('exams')
                && Schema::hasColumn('exams', 'one_attempt_only')
                && ! DB::table('migrations')->where('migration', $migrationName)->exists()
            ) {
                DB::table('exams')
                    ->where(function ($q) {
                        $q->where('exam_type', Exam::TYPE_PRACTICE)
                          ->orWhereNull('exam_type');
                    })
                    ->update(['one_attempt_only' => false]);

                $nextBatch = ((int) DB::table('migrations')->max('batch')) + 1;
                DB::table('migrations')->insert([
                    'migration' => $migrationName,
                    'batch' => $nextBatch,
                ]);
            }

            // One-time self-healing backfill for attempt_type on historical submissions
            $attemptMigrationName = '2026_12_06_000002_add_attempt_type_to_exam_submissions_table';
            if (
                Schema::hasTable('migrations')
                && Schema::hasTable('exam_submissions')
                && Schema::hasColumn('exam_submissions', 'attempt_type')
                && Schema::hasTable('exams')
                && ! DB::table('migrations')->where('migration', $attemptMigrationName)->exists()
            ) {
                $liveSubIds = DB::table('exam_submissions')
                    ->join('exams', 'exams.id', '=', 'exam_submissions.exam_id')
                    ->where('exams.exam_type', Exam::TYPE_LIVE)
                    ->where(function ($q) {
                        $q->whereNull('exams.end_time')
                          ->orWhereColumn('exam_submissions.started_at', '<=', 'exams.end_time');
                    })
                    ->pluck('exam_submissions.id');

                if ($liveSubIds->isNotEmpty()) {
                    foreach ($liveSubIds->chunk(500) as $chunk) {
                        DB::table('exam_submissions')
                            ->whereIn('id', $chunk->all())
                            ->update(['attempt_type' => ExamSubmission::ATTEMPT_LIVE]);
                    }
                }

                $nextBatch = ((int) DB::table('migrations')->max('batch')) + 1;
                DB::table('migrations')->insert([
                    'migration' => $attemptMigrationName,
                    'batch' => $nextBatch,
                ]);
            }

            static::$schemaEnsured = true;
            \Illuminate\Support\Facades\Cache::forever('schema_checked_anticheat_v1', true);
        } catch (\Throwable $e) {
            // Ignore in early boot / read-only contexts
        }
    }
}
