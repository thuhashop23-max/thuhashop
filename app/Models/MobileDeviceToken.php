<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class MobileDeviceToken extends Model
{
    protected static bool $tableChecked = false;

    protected $fillable = [
        'user_id',
        'expo_push_token',
        'platform',
        'device_name',
        'app_version',
        'last_seen_at',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    public static function ensureTableExists(): void
    {
        if (self::$tableChecked) {
            return;
        }

        try {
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
                    $table->json('mobile_app_settings')->nullable();
                });
            }

            self::$tableChecked = true;
        } catch (\Throwable $e) {
            // Ignore during early bootstrap
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
