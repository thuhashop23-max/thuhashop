<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ExamQuestion extends Model
{
    public const TYPE_SINGLE_CHOICE = 'single_choice';
    public const TYPE_MULTIPLE_CHOICE = 'multiple_choice';
    public const TYPE_WRITTEN_PAPER = 'written_paper';
    public const TYPE_FILL_BLANKS = 'fill_in_the_blank';

    protected static bool $meritSchemaChecked = false;

    protected $fillable = [
        'exam_id',
        'question_text',
        'question_type',
        'marks',
        'negative_marks',
        'is_advanced',
        'attachment_url',
        'explanation',
        'order',
        'options',
        'correct_answers',
    ];

    protected $casts = [
        'marks' => 'float',
        'negative_marks' => 'float',
        'is_advanced' => 'boolean',
        'order' => 'integer',
        'options' => 'array',
        'correct_answers' => 'array',
    ];

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /**
     * Self-healing schema check for 4-step Merit Ranking Policy columns.
     */
    public static function ensureMeritSchema(): void
    {
        if (static::$meritSchemaChecked || \Illuminate\Support\Facades\Cache::has('schema_checked_merit_v1')) {
            static::$meritSchemaChecked = true;
            return;
        }

        try {
            if (Schema::hasTable('exam_questions') && ! Schema::hasColumn('exam_questions', 'is_advanced')) {
                Schema::table('exam_questions', function (Blueprint $table) {
                    $table->boolean('is_advanced')->default(false)->after('negative_marks');
                });
            }

            if (Schema::hasTable('exam_submissions')) {
                if (! Schema::hasColumn('exam_submissions', 'advanced_correct_count')) {
                    Schema::table('exam_submissions', function (Blueprint $table) {
                        $table->integer('advanced_correct_count')->default(0)->after('total_correct');
                    });
                }

                if (! Schema::hasColumn('exam_submissions', 'completion_time_seconds')) {
                    Schema::table('exam_submissions', function (Blueprint $table) {
                        $table->integer('completion_time_seconds')->nullable()->after('submitted_at');
                    });

                    // Backfill existing submissions once
                    $rows = DB::table('exam_submissions')
                        ->whereNull('completion_time_seconds')
                        ->whereNotNull('started_at')
                        ->whereNotNull('submitted_at')
                        ->select('id', 'started_at', 'submitted_at')
                        ->get();

                    foreach ($rows as $row) {
                        $startTs = strtotime((string) $row->started_at);
                        $endTs = strtotime((string) $row->submitted_at);
                        if ($startTs !== false && $endTs !== false) {
                            DB::table('exam_submissions')
                                ->where('id', $row->id)
                                ->update(['completion_time_seconds' => max(0, $endTs - $startTs)]);
                        }
                    }
                }
            }

            static::$meritSchemaChecked = true;
            \Illuminate\Support\Facades\Cache::forever('schema_checked_merit_v1', true);
        } catch (\Throwable $e) {
            // Ignore in read-only or early boot contexts
        }
    }
}
