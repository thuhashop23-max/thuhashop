<?php

namespace Tests\Feature;

use App\Models\MobileDeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileAppApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_mobile_config_returns_platform_checkout_flags_and_branding(): void
    {
        $res = $this->getJson('/api/mobile/config');
        $res->assertOk()
            ->assertJsonPath('mobile.android_in_app_checkout', true)
            ->assertJsonPath('mobile.ios_in_app_checkout', false)
            ->assertJsonStructure([
                'site_name',
                'primary_color',
                'mobile' => [
                    'android_in_app_checkout',
                    'ios_in_app_checkout',
                    'min_android_version',
                    'latest_android_version',
                    'min_ios_version',
                    'latest_ios_version',
                ],
                'payments' => [
                    'manual_enabled',
                    'bkash_enabled',
                    'shurjopay_enabled',
                ],
                'server_now',
            ]);
    }

    public function test_student_can_register_and_unregister_push_token_and_admin_can_update_settings_and_broadcast(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'status' => 'active']);
        $student = User::factory()->create(['role' => User::ROLE_STUDENT, 'status' => 'active']);

        Sanctum::actingAs($student);
        $this->postJson('/api/mobile/push-tokens', [
            'expo_push_token' => 'ExponentPushToken[test-token-12345]',
            'platform' => 'android',
            'device_name' => 'Samsung Galaxy A54',
            'app_version' => '1.0.0',
        ])->assertCreated();

        $this->assertDatabaseHas('mobile_device_tokens', [
            'user_id' => $student->id,
            'expo_push_token' => 'ExponentPushToken[test-token-12345]',
            'platform' => 'android',
        ]);

        // Admin updates mobile app settings (e.g. toggle iOS checkout or force version)
        Sanctum::actingAs($admin);
        $this->putJson('/api/admin/website-settings/mobile-app', [
            'android_in_app_checkout' => true,
            'ios_in_app_checkout' => false,
            'latest_android_version' => '1.1.0',
        ])->assertOk()
            ->assertJsonPath('mobile.latest_android_version', '1.1.0');

        // Admin sends push broadcast
        Http::fake([
            'https://exp.host/--/api/v2/push/send' => Http::response(['data' => [['status' => 'ok']]], 200),
        ]);

        $this->postJson('/api/admin/mobile/push-broadcast', [
            'title' => 'লাইভ ক্লাস শুরু হচ্ছে!',
            'body' => 'আজ বিকাল ৪টায় পদার্থবিজ্ঞান লাইভ ক্লাস।',
        ])->assertOk()
            ->assertJsonPath('sent_count', 1);

        // Student unregisters push token on logout
        Sanctum::actingAs($student);
        $this->deleteJson('/api/mobile/push-tokens', [
            'expo_push_token' => 'ExponentPushToken[test-token-12345]',
        ])->assertOk();

        $this->assertSame(0, MobileDeviceToken::count());
    }
}
