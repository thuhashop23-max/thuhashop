<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courses') && ! Schema::hasColumn('courses', 'faqs')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->json('faqs')->nullable()->after('features');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('courses') && Schema::hasColumn('courses', 'faqs')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('faqs');
            });
        }
    }
};
