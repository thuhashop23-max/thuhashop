<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('exams') && Schema::hasColumn('exams', 'one_attempt_only')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->boolean('one_attempt_only')->default(false)->change();
            });

            DB::table('exams')
                ->where(function ($q) {
                    $q->where('exam_type', 'practice')
                      ->orWhereNull('exam_type');
                })
                ->update(['one_attempt_only' => false]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('exams') && Schema::hasColumn('exams', 'one_attempt_only')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->boolean('one_attempt_only')->default(true)->change();
            });
        }
    }
};
