<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('exam_questions') && ! Schema::hasColumn('exam_questions', 'is_advanced')) {
            Schema::table('exam_questions', function (Blueprint $table) {
                $table->boolean('is_advanced')->default(false)->after('negative_marks');
                $table->index(['exam_id', 'is_advanced'], 'exam_questions_exam_advanced_idx');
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
            }

            // Backfill completion_time_seconds for existing submitted/evaluated submissions
            $existing = DB::table('exam_submissions')
                ->whereNull('completion_time_seconds')
                ->whereNotNull('started_at')
                ->whereNotNull('submitted_at')
                ->select('id', 'started_at', 'submitted_at')
                ->get();

            foreach ($existing as $row) {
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

    public function down(): void
    {
        if (Schema::hasTable('exam_questions') && Schema::hasColumn('exam_questions', 'is_advanced')) {
            Schema::table('exam_questions', function (Blueprint $table) {
                $table->dropIndex('exam_questions_exam_advanced_idx');
                $table->dropColumn('is_advanced');
            });
        }

        if (Schema::hasTable('exam_submissions')) {
            Schema::table('exam_submissions', function (Blueprint $table) {
                if (Schema::hasColumn('exam_submissions', 'advanced_correct_count')) {
                    $table->dropColumn('advanced_correct_count');
                }
                if (Schema::hasColumn('exam_submissions', 'completion_time_seconds')) {
                    $table->dropColumn('completion_time_seconds');
                }
            });
        }
    }
};
