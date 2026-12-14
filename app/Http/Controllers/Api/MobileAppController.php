<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\MobileDeviceToken;
use App\Models\WebsiteSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class MobileAppController extends Controller
{
    /**
     * Public mobile app configuration: branding, payment toggles (Android vs iOS App Store mode),
     * minimum/latest app versions, and maintenance status.
     */
    public function config(): JsonResponse
    {
        MobileDeviceToken::ensureTableExists();

        $settings = WebsiteSetting::current();
        $mobileConfig = array_merge(
            WebsiteSetting::defaultMobileAppSettings(),
            is_array($settings->mobile_app_settings) ? $settings->mobile_app_settings : []
        );

        $manualPayment = is_array($settings->manual_payment_settings)
            ? $settings->manual_payment_settings
            : WebsiteSetting::defaultManualPaymentSettings();

        $bkashSettings = is_array($settings->bkash_settings) ? $settings->bkash_settings : [];
        $shurjopaySettings = is_array($settings->shurjopay_settings) ? $settings->shurjopay_settings : [];
        $plyrSettings = array_merge(
            WebsiteSetting::defaultPlyrSettings(),
            is_array($settings->plyr_settings) ? $settings->plyr_settings : []
        );

        return response()->json([
            'site_name' => $settings->site_name ?: 'Monologue Edu',
            'site_tagline' => $settings->site_tagline ?: 'Smart Learning Platform',
            'logo_url' => $settings->logo_url,
            'primary_color' => $settings->primary_color ?: '#0B4B34',
            'secondary_color' => $settings->secondary_color ?: '#0284c7',
            'contact_email' => $settings->contact_email,
            'contact_phone' => $settings->contact_phone,
            'mobile' => $mobileConfig,
            'plyr_settings' => $plyrSettings,
            'payments' => [
                'manual_enabled' => (bool) ($manualPayment['enabled'] ?? true),
                'manual_settings' => $manualPayment,
                'bkash_enabled' => (bool) ($bkashSettings['enabled'] ?? false),
                'shurjopay_enabled' => (bool) ($shurjopaySettings['enabled'] ?? false),
            ],
            'server_now' => now()->toISOString(),
        ]);
    }

    /**
     * Register or update an authenticated user's Expo Push Token.
     */
    public function registerPushToken(Request $request): JsonResponse
    {
        MobileDeviceToken::ensureTableExists();

        $validated = $request->validate([
            'expo_push_token' => ['required', 'string', 'max:255'],
            'platform' => ['nullable', 'string', 'in:android,ios,web'],
            'device_name' => ['nullable', 'string', 'max:150'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        $token = MobileDeviceToken::updateOrCreate(
            ['expo_push_token' => $validated['expo_push_token']],
            [
                'user_id' => $request->user()->id,
                'platform' => $validated['platform'] ?? 'android',
                'device_name' => $validated['device_name'] ?? null,
                'app_version' => $validated['app_version'] ?? null,
                'last_seen_at' => now(),
            ]
        );

        return response()->json([
            'message' => 'Push notification token registered.',
            'device' => $token,
        ], 201);
    }

    /**
     * Unregister a push token on logout.
     */
    public function unregisterPushToken(Request $request): JsonResponse
    {
        MobileDeviceToken::ensureTableExists();

        $validated = $request->validate([
            'expo_push_token' => ['required', 'string', 'max:255'],
        ]);

        MobileDeviceToken::where('user_id', $request->user()->id)
            ->where('expo_push_token', $validated['expo_push_token'])
            ->delete();

        return response()->json([
            'message' => 'Push notification token removed.',
        ]);
    }

    /**
     * Admin: Update mobile app settings (including Android/iOS checkout flags & version control).
     */
    public function updateMobileSettings(Request $request): JsonResponse
    {
        MobileDeviceToken::ensureTableExists();

        $validated = $request->validate([
            'android_in_app_checkout' => ['nullable', 'boolean'],
            'ios_in_app_checkout' => ['nullable', 'boolean'],
            'min_android_version' => ['nullable', 'string', 'max:30'],
            'latest_android_version' => ['nullable', 'string', 'max:30'],
            'android_store_url' => ['nullable', 'string', 'max:500'],
            'min_ios_version' => ['nullable', 'string', 'max:30'],
            'latest_ios_version' => ['nullable', 'string', 'max:30'],
            'ios_store_url' => ['nullable', 'string', 'max:500'],
            'maintenance_mode' => ['nullable', 'boolean'],
            'maintenance_message' => ['nullable', 'string', 'max:500'],
            'support_whatsapp' => ['nullable', 'string', 'max:50'],
            'website_url' => ['nullable', 'string', 'max:300'],
        ]);

        $settings = WebsiteSetting::current();
        $current = array_merge(
            WebsiteSetting::defaultMobileAppSettings(),
            is_array($settings->mobile_app_settings) ? $settings->mobile_app_settings : []
        );

        $settings->mobile_app_settings = array_merge($current, $validated);
        $settings->save();

        return response()->json([
            'message' => 'মোবাইল অ্যাপ সেটিংস সফলভাবে সংরক্ষণ করা হয়েছে।',
            'mobile' => $settings->mobile_app_settings,
        ]);
    }

    /**
     * Admin: Send push notification broadcast to all mobile users or a specific course's enrolled students.
     */
    public function sendPushBroadcast(Request $request): JsonResponse
    {
        MobileDeviceToken::ensureTableExists();

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:500'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'data' => ['nullable', 'array'],
        ]);

        $query = MobileDeviceToken::query();
        if (! empty($validated['course_id'])) {
            $userIds = Enrollment::where('course_id', $validated['course_id'])
                ->where('status', Enrollment::STATUS_ACTIVE)
                ->pluck('user_id');
            $query->whereIn('user_id', $userIds);
        }

        $tokens = $query->pluck('expo_push_token')->filter()->unique()->values();
        if ($tokens->isEmpty()) {
            return response()->json([
                'message' => 'কোনো রেজিস্টার্ড মোবাইল ডিভাইস পাওয়া যায়নি।',
                'sent_count' => 0,
            ]);
        }

        $sentCount = 0;
        foreach ($tokens->chunk(100) as $chunk) {
            $messages = $chunk->map(fn (string $token) => [
                'to' => $token,
                'sound' => 'default',
                'title' => $validated['title'],
                'body' => $validated['body'],
                'data' => $validated['data'] ?? [],
            ])->values()->all();

            $response = Http::timeout(15)->post('https://exp.host/--/api/v2/push/send', $messages);
            if ($response->successful()) {
                $sentCount += count($messages);
            }
        }

        return response()->json([
            'message' => "{$sentCount} টি ডিভাইসে পুশ নোটিফিকেশন পাঠানো হয়েছে।",
            'sent_count' => $sentCount,
        ]);
    }
}
