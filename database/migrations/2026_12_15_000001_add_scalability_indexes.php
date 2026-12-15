<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addIndexIfMissing = static function (string $tableName, array $columns, string $indexName): void {
            if (! Schema::hasTable($tableName)) {
                return;
            }
            foreach ($columns as $col) {
                if (! Schema::hasColumn($tableName, $col)) {
                    return;
                }
            }
            try {
                $existing = DB::select("SHOW INDEX FROM `{$tableName}` WHERE Key_name = ?", [$indexName]);
                if (! empty($existing)) {
                    return;
                }
            } catch (\Throwable $e) {
                // Non-MySQL fallback: let Blueprint try safely
            }

            try {
                Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName) {
                    $table->index($columns, $indexName);
                });
            } catch (\Throwable $e) {
                // Ignore duplicate index errors
            }
        };

        $addIndexIfMissing('enrollments', ['user_id', 'status'], 'idx_enrollments_user_status');
        $addIndexIfMissing('enrollments', ['course_id', 'status'], 'idx_enrollments_course_status');
        $addIndexIfMissing('lesson_progress', ['user_id', 'course_id', 'is_completed'], 'idx_lp_user_course_comp');
        $addIndexIfMissing('exam_submissions', ['exam_id', 'status', 'verification_status', 'obtained_marks'], 'idx_es_merit_lookup');
        $addIndexIfMissing('exam_submissions', ['user_id', 'exam_id', 'status'], 'idx_es_user_exam_status');
        $addIndexIfMissing('orders', ['payment_status', 'created_at'], 'idx_orders_pay_created');
        $addIndexIfMissing('orders', ['user_id', 'created_at'], 'idx_orders_user_created');
        $addIndexIfMissing('otp_verifications', ['phone', 'verified_at', 'created_at'], 'idx_otp_phone_verified_created');
        $addIndexIfMissing('personal_access_tokens', ['tokenable_type', 'tokenable_id', 'last_used_at'], 'idx_pat_owner_last_used');
    }

    public function down(): void
    {
        $dropIfExists = static function (string $tableName, string $indexName): void {
            if (! Schema::hasTable($tableName)) {
                return;
            }
            try {
                Schema::table($tableName, function (Blueprint $table) use ($indexName) {
                    $table->dropIndex($indexName);
                });
            } catch (\Throwable $e) {
            }
        };

        $dropIfExists('enrollments', 'idx_enrollments_user_status');
        $dropIfExists('enrollments', 'idx_enrollments_course_status');
        $dropIfExists('lesson_progress', 'idx_lp_user_course_comp');
        $dropIfExists('exam_submissions', 'idx_es_merit_lookup');
        $dropIfExists('exam_submissions', 'idx_es_user_exam_status');
        $dropIfExists('orders', 'idx_orders_pay_created');
        $dropIfExists('orders', 'idx_orders_user_created');
        $dropIfExists('otp_verifications', 'idx_otp_phone_verified_created');
        $dropIfExists('personal_access_tokens', 'idx_pat_owner_last_used');
    }
};
