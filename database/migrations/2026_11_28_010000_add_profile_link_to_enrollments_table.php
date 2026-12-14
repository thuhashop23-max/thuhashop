<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('enrollments')) {
            Schema::table('enrollments', function (Blueprint $table) {
                if (!Schema::hasColumn('enrollments', 'profile_link')) {
                    $table->string('profile_link', 500)->nullable()->after('access_key');
                }
                if (!Schema::hasColumn('enrollments', 'access_key_verified_at')) {
                    $table->timestamp('access_key_verified_at')->nullable()->after('profile_link');
                }
                if (!Schema::hasColumn('enrollments', 'access_key_verified_by')) {
                    $table->unsignedBigInteger('access_key_verified_by')->nullable()->after('access_key_verified_at');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('enrollments')) {
            Schema::table('enrollments', function (Blueprint $table) {
                if (Schema::hasColumn('enrollments', 'access_key_verified_by')) {
                    $table->dropColumn('access_key_verified_by');
                }
                if (Schema::hasColumn('enrollments', 'access_key_verified_at')) {
                    $table->dropColumn('access_key_verified_at');
                }
                if (Schema::hasColumn('enrollments', 'profile_link')) {
                    $table->dropColumn('profile_link');
                }
            });
        }
    }
};
