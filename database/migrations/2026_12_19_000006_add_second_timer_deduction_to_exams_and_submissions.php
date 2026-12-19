<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('exam_settings')) {
            Schema::create('exam_settings', function (Blueprint $table) {
                $table->id();
                $table->decimal('second_timer_penalty_marks', 8, 2)->default(5.00);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('exams') && ! Schema::hasColumn('exams', 'enable_second_timer_deduction')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->boolean('enable_second_timer_deduction')->default(false)->after('negative_marks');
            });
        }

        if (Schema::hasTable('exam_submissions')) {
            Schema::table('exam_submissions', function (Blueprint $table) {
                if (! Schema::hasColumn('exam_submissions', 'is_second_timer')) {
                    $table->boolean('is_second_timer')->default(false)->after('negative_marks_deducted');
                }
                if (! Schema::hasColumn('exam_submissions', 'second_timer_penalty')) {
                    $table->decimal('second_timer_penalty', 8, 2)->default(0)->after('is_second_timer');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('exam_submissions')) {
            Schema::table('exam_submissions', function (Blueprint $table) {
                foreach (['second_timer_penalty', 'is_second_timer'] as $col) {
                    if (Schema::hasColumn('exam_submissions', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('exams') && Schema::hasColumn('exams', 'enable_second_timer_deduction')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->dropColumn('enable_second_timer_deduction');
            });
        }

        Schema::dropIfExists('exam_settings');
    }
};
