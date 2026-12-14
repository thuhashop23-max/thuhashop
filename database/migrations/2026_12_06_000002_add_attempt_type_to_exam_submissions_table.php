<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('exam_submissions') && ! Schema::hasColumn('exam_submissions', 'attempt_type')) {
            Schema::table('exam_submissions', function (Blueprint $table) {
                $table->string('attempt_type', 20)->default('practice')->after('status');
                $table->index(['exam_id', 'attempt_type']);
            });

            if (Schema::hasTable('exams')) {
                $liveSubIds = DB::table('exam_submissions')
                    ->join('exams', 'exams.id', '=', 'exam_submissions.exam_id')
                    ->where('exams.exam_type', 'live')
                    ->where(function ($q) {
                        $q->whereNull('exams.end_time')
                          ->orWhereColumn('exam_submissions.started_at', '<=', 'exams.end_time');
                    })
                    ->pluck('exam_submissions.id');

                if ($liveSubIds->isNotEmpty()) {
                    foreach ($liveSubIds->chunk(500) as $chunk) {
                        DB::table('exam_submissions')
                            ->whereIn('id', $chunk->all())
                            ->update(['attempt_type' => 'live']);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('exam_submissions') && Schema::hasColumn('exam_submissions', 'attempt_type')) {
            Schema::table('exam_submissions', function (Blueprint $table) {
                $table->dropIndex(['exam_id', 'attempt_type']);
                $table->dropColumn('attempt_type');
            });
        }
    }
};
