<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media')) {
            Schema::table('media', function (Blueprint $table) {
                $table->string('file_name', 512)->change();
                $table->string('file_path', 512)->change();
                $table->text('url')->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('media')) {
            Schema::table('media', function (Blueprint $table) {
                $table->string('file_name', 255)->change();
                $table->string('file_path', 255)->change();
                $table->string('url', 255)->change();
            });
        }
    }
};
