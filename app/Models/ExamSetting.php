<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class ExamSetting extends Model
{
    protected $fillable = [
        'second_timer_penalty_marks',
    ];

    protected $casts = [
        'second_timer_penalty_marks' => 'float',
    ];

    protected static bool $schemaEnsured = false;

    public static function ensureSchema(): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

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

    public static function current(): self
    {
        self::ensureSchema();

        return self::firstOrCreate([], [
            'second_timer_penalty_marks' => 5.00,
        ]);
    }
}
