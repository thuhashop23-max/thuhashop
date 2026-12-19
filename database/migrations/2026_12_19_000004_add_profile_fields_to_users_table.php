<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'guardian_phone')) {
                $table->string('guardian_phone', 30)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('users', 'guardian_address')) {
                $table->string('guardian_address', 500)->nullable()->after('guardian_phone');
            }
            if (! Schema::hasColumn('users', 't_shirt_size')) {
                $table->string('t_shirt_size', 20)->nullable()->after('guardian_address');
            }
            if (! Schema::hasColumn('users', 'date_of_birth')) {
                $table->date('date_of_birth')->nullable()->after('t_shirt_size');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            foreach (['date_of_birth', 't_shirt_size', 'guardian_address', 'guardian_phone'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
