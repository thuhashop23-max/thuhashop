<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'phone_verified_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('phone_verified_at')->nullable()->after('phone');
            });
        }

        if (Schema::hasTable('exams')) {
            Schema::table('exams', function (Blueprint $table) {
                if (! Schema::hasColumn('exams', 'one_attempt_only')) {
                    $table->boolean('one_attempt_only')->default(true)->after('end_time');
                }
                if (! Schema::hasColumn('exams', 'require_phone_verification')) {
                    $table->boolean('require_phone_verification')->default(false)->after('one_attempt_only');
                }
                if (! Schema::hasColumn('exams', 'randomize_questions')) {
                    $table->boolean('randomize_questions')->default(true)->after('require_phone_verification');
                }
                if (! Schema::hasColumn('exams', 'randomize_options')) {
                    $table->boolean('randomize_options')->default(true)->after('randomize_questions');
                }
                if (! Schema::hasColumn('exams', 'enforce_single_device')) {
                    $table->boolean('enforce_single_device')->default(true)->after('randomize_options');
                }
                if (! Schema::hasColumn('exams', 'detect_tab_switching')) {
                    $table->boolean('detect_tab_switching')->default(true)->after('enforce_single_device');
                }
                if (! Schema::hasColumn('exams', 'max_tab_switches')) {
                    $table->unsignedInteger('max_tab_switches')->default(3)->after('detect_tab_switching');
                }
                if (! Schema::hasColumn('exams', 'require_admin_verification')) {
                    $table->boolean('require_admin_verification')->default(false)->after('max_tab_switches');
                }
            });
        }

        if (Schema::hasTable('exam_submissions')) {
            Schema::table('exam_submissions', function (Blueprint $table) {
                if (! Schema::hasColumn('exam_submissions', 'expires_at')) {
                    $table->timestamp('expires_at')->nullable()->after('started_at');
                }
                if (! Schema::hasColumn('exam_submissions', 'question_order')) {
                    $table->json('question_order')->nullable()->after('expires_at');
                }
                if (! Schema::hasColumn('exam_submissions', 'option_orders')) {
                    $table->json('option_orders')->nullable()->after('question_order');
                }
                if (! Schema::hasColumn('exam_submissions', 'draft_answers')) {
                    $table->json('draft_answers')->nullable()->after('option_orders');
                }
                if (! Schema::hasColumn('exam_submissions', 'auto_submitted')) {
                    $table->boolean('auto_submitted')->default(false)->after('status');
                }
                if (! Schema::hasColumn('exam_submissions', 'auto_submit_reason')) {
                    $table->string('auto_submit_reason', 60)->nullable()->after('auto_submitted');
                }
                if (! Schema::hasColumn('exam_submissions', 'exam_session_token')) {
                    $table->string('exam_session_token', 64)->nullable()->after('auto_submit_reason');
                }
                if (! Schema::hasColumn('exam_submissions', 'start_ip')) {
                    $table->string('start_ip', 45)->nullable()->after('exam_session_token');
                }
                if (! Schema::hasColumn('exam_submissions', 'start_user_agent')) {
                    $table->string('start_user_agent', 500)->nullable()->after('start_ip');
                }
                if (! Schema::hasColumn('exam_submissions', 'tab_switch_count')) {
                    $table->unsignedInteger('tab_switch_count')->default(0)->after('start_user_agent');
                }
                if (! Schema::hasColumn('exam_submissions', 'suspicious_events_count')) {
                    $table->unsignedInteger('suspicious_events_count')->default(0)->after('tab_switch_count');
                }
                if (! Schema::hasColumn('exam_submissions', 'is_flagged_suspicious')) {
                    $table->boolean('is_flagged_suspicious')->default(false)->after('suspicious_events_count');
                }
                if (! Schema::hasColumn('exam_submissions', 'verification_status')) {
                    $table->string('verification_status', 30)->default('pending')->after('is_flagged_suspicious');
                }
                if (! Schema::hasColumn('exam_submissions', 'verified_by')) {
                    $table->foreignId('verified_by')->nullable()->after('verification_status')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_submissions', 'verified_at')) {
                    $table->timestamp('verified_at')->nullable()->after('verified_by');
                }
                if (! Schema::hasColumn('exam_submissions', 'verification_notes')) {
                    $table->text('verification_notes')->nullable()->after('verified_at');
                }
            });
        }

        if (! Schema::hasTable('exam_activity_logs')) {
            Schema::create('exam_activity_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('exam_id')->constrained('exams')->cascadeOnDelete();
                $table->foreignId('submission_id')->constrained('exam_submissions')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('event_type', 60);
                $table->string('severity', 20)->default('medium'); // low, medium, high, critical
                $table->json('details')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 500)->nullable();
                $table->timestamp('occurred_at')->useCurrent();
                $table->timestamps();

                $table->index(['submission_id', 'occurred_at']);
                $table->index(['exam_id', 'event_type']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_activity_logs');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'phone_verified_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('phone_verified_at');
            });
        }
    }
};
