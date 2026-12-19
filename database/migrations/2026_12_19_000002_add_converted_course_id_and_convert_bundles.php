<?php

use App\Services\BundleToCourseConverter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('course_bundles') && ! Schema::hasColumn('course_bundles', 'converted_course_id')) {
            Schema::table('course_bundles', function (Blueprint $table) {
                $table->unsignedBigInteger('converted_course_id')->nullable()->after('status');
                $table->index('converted_course_id');
            });
        }

        if (Schema::hasTable('course_bundles') && Schema::hasTable('courses')) {
            app(BundleToCourseConverter::class)->convertAll();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('course_bundles') && Schema::hasColumn('course_bundles', 'converted_course_id')) {
            Schema::table('course_bundles', function (Blueprint $table) {
                $table->dropIndex(['converted_course_id']);
                $table->dropColumn('converted_course_id');
            });
        }
    }
};
