<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mobile_device_tokens')) {
            Schema::create('mobile_device_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('expo_push_token', 255)->unique();
                $table->string('platform', 20)->default('android');
                $table->string('device_name', 150)->nullable();
                $table->string('app_version', 40)->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'platform']);
            });
        }

        if (Schema::hasTable('website_settings') && ! Schema::hasColumn('website_settings', 'mobile_app_settings')) {
            Schema::table('website_settings', function (Blueprint $table) {
                $table->json('mobile_app_settings')->nullable()->after('plyr_settings');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_device_tokens');

        if (Schema::hasTable('website_settings') && Schema::hasColumn('website_settings', 'mobile_app_settings')) {
            Schema::table('website_settings', function (Blueprint $table) {
                $table->dropColumn('mobile_app_settings');
            });
        }
    }
};
