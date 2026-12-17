<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('website_settings')) {
            if (! Schema::hasColumn('website_settings', 'sslcommerz_settings')) {
                Schema::table('website_settings', function (Blueprint $table) {
                    $table->json('sslcommerz_settings')->nullable()->after('manual_payment_settings');
                });
            }

            if (Schema::hasColumn('website_settings', 'shurjopay_settings')) {
                Schema::table('website_settings', function (Blueprint $table) {
                    $table->dropColumn('shurjopay_settings');
                });
            }
        }

        if (Schema::hasTable('courses')) {
            if (! Schema::hasColumn('courses', 'enable_sslcommerz')) {
                Schema::table('courses', function (Blueprint $table) {
                    $table->boolean('enable_sslcommerz')->default(true)->after('enable_manual_payment');
                });
            }

            if (Schema::hasColumn('courses', 'enable_shurjopay')) {
                Schema::table('courses', function (Blueprint $table) {
                    $table->dropColumn('enable_shurjopay');
                });
            }
        }

        if (Schema::hasTable('roles')) {
            foreach (DB::table('roles')->select('id', 'permissions')->cursor() as $role) {
                $perms = json_decode((string) $role->permissions, true);
                if (! is_array($perms)) {
                    continue;
                }
                if (in_array('payments.shurjopay', $perms, true)) {
                    $updated = array_values(array_unique(array_map(
                        static fn ($p) => $p === 'payments.shurjopay' ? 'payments.sslcommerz' : $p,
                        $perms
                    )));
                    DB::table('roles')->where('id', $role->id)->update([
                        'permissions' => json_encode($updated),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('website_settings') && Schema::hasColumn('website_settings', 'sslcommerz_settings')) {
            Schema::table('website_settings', function (Blueprint $table) {
                $table->dropColumn('sslcommerz_settings');
            });
        }

        if (Schema::hasTable('courses') && Schema::hasColumn('courses', 'enable_sslcommerz')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('enable_sslcommerz');
            });
        }
    }
};
