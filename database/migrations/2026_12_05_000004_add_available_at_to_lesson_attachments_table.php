<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lesson_attachments') && ! Schema::hasColumn('lesson_attachments', 'available_at')) {
            Schema::table('lesson_attachments', function (Blueprint $table) {
                $table->dateTime('available_at')->nullable()->after('is_private');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('lesson_attachments') && Schema::hasColumn('lesson_attachments', 'available_at')) {
            Schema::table('lesson_attachments', function (Blueprint $table) {
                $table->dropColumn('available_at');
            });
        }
    }
};
