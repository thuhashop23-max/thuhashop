<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use App\Models\WebsiteSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SslcommerzService
{
    /**
     * Get active SSLCommerz settings from WebsiteSetting.
     */
    public static function getSettings(): array
    {
        $setting = WebsiteSetting::current();
        $defaults = WebsiteSetting::defaultSslcommerzSettings();
        $saved = is_array($setting->sslcommerz_settings) ? $setting->sslcommerz_settings : [];

        return array_merge($defaults, $saved);
    }

    /**
     * Resolve active credentials based on environment (sandbox vs live).
     */
    public static function resolveCredentials(?array $override = null): array
    {
        $settings = $override ? array_merge(static::getSettings(), $override) : static::getSettings();
        $isLive = ($settings['environment'] ?? 'live') === 'live';

        $baseUrl = $isLive
            ? 'https://securepay.sslcommerz.com'
            : 'https://sandbox.sslcommerz.com';

        $storeId = $isLive
            ? trim((string) ($settings['live_store_id'] ?? ''))
            : trim((string) ($settings['sandbox_store_id'] ?? ''));

        $storePassword = $isLive
            ? (string) ($settings['live_store_password'] ?? '')
            : (string) ($settings['sandbox_store_password'] ?? '');

        return [
            'enabled' => (bool) ($settings['enabled'] ?? false),
            'is_live' => $isLive,
            'environment' => $isLive ? 'live' : 'sandbox',
            'base_url' => rtrim($baseUrl, '/'),
            'store_id' => $storeId,
            'store_password' => $storePassword,
        ];
    }

    /**
     * Test connection with SSLCommerz v4 session API using current or provided credentials.
     */
    public static function testConnection(array $override = []): array
    {
        $creds = static::resolveCredentials($override);

        if (empty($creds['store_id']) || empty($creds['store_password'])) {
            return [
                'success' => false,
                'message' => 'Store ID এবং Store Password পূরণ করুন।',
            ];
        }

        try {
            $payload = [
                'store_id' => $creds['store_id'],
                'store_passwd' => $creds['store_password'],
                'total_amount' => '10.00',
                'currency' => 'BDT',
                'tran_id' => 'TEST_' . strtoupper(uniqid()),
                'success_url' => url('/api/payment/sslcommerz/success'),
                'fail_url' => url('/api/payment/sslcommerz/fail'),
                'cancel_url' => url('/api/payment/sslcommerz/cancel'),
                'ipn_url' => url('/api/payment/sslcommerz/ipn'),
                'shipping_method' => 'NO',
                'product_name' => 'Connection Verification',
                'product_category' => 'Online Course',
                'product_profile' => 'non-physical-goods',
                'cus_name' => 'Test User',
                'cus_email' => 'support@thuhashop.com',
                'cus_add1' => 'Dhaka',
                'cus_city' => 'Dhaka',
                'cus_postcode' => '1200',
                'cus_country' => 'Bangladesh',
                'cus_phone' => '01700000000',
            ];

            $response = Http::asForm()->timeout(20)->post($creds['base_url'] . '/gwprocess/v4/api.php', $payload);
            $data = $response->json() ?? [];

            if ($response->successful() && strtoupper((string) ($data['status'] ?? '')) === 'SUCCESS') {
                return [
                    'success' => true,
                    'message' => 'SSLCommerz কানেকশন সফল হয়েছে! (' . ($creds['is_live'] ? 'Live' : 'Sandbox') . ')',
                    'store_id' => $creds['store_id'],
                    'environment' => $creds['environment'],
                ];
            }

            return [
                'success' => false,
                'message' => $data['failedreason'] ?? ($data['message'] ?? 'SSLCommerz authentication failed. Please check Store ID and Store Password.'),
            ];
        } catch (\Throwable $e) {
            Log::error('SSLCommerz testConnection failed: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Connection to SSLCommerz failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Initiate hosted SSLCommerz v4 checkout session and return GatewayPageURL.
     */
    public static function initiatePayment(Order $order, User $user): array
    {
        $creds = static::resolveCredentials();

        if (! $creds['enabled']) {
            return [
                'success' => false,
                'message' => 'SSLCommerz payment gateway is currently disabled by administrator.',
            ];
        }

        if (empty($creds['store_id']) || empty($creds['store_password'])) {
            return [
                'success' => false,
                'message' => 'SSLCommerz Store ID বা Store Password কনফিগার করা হয়নি।',
            ];
        }

        $tranId = $order->order_number . '_' . substr(md5(uniqid('', true)), 0, 6);
        $courseTitle = $order->course?->title ?? 'Course Enrollment';
        $customerEmail = $user->email ?: ($user->phone . '@thuhashop.local');
        $customerPhone = $user->phone ?: '01700000000';

        $payload = [
            'store_id' => $creds['store_id'],
            'store_passwd' => $creds['store_password'],
            'total_amount' => number_format((float) $order->final_amount, 2, '.', ''),
            'currency' => 'BDT',
            'tran_id' => $tranId,
            'success_url' => url('/api/payment/sslcommerz/success'),
            'fail_url' => url('/api/payment/sslcommerz/fail'),
            'cancel_url' => url('/api/payment/sslcommerz/cancel'),
            'ipn_url' => url('/api/payment/sslcommerz/ipn'),
            'shipping_method' => 'NO',
            'num_of_item' => 1,
            'product_name' => mb_substr($courseTitle, 0, 250),
            'product_category' => 'Online Course',
            'product_profile' => 'non-physical-goods',
            'cus_name' => mb_substr($user->name ?: 'Student', 0, 50),
            'cus_email' => mb_substr($customerEmail, 0, 50),
            'cus_add1' => 'Bangladesh',
            'cus_city' => 'Dhaka',
            'cus_postcode' => '1200',
            'cus_country' => 'Bangladesh',
            'cus_phone' => mb_substr($customerPhone, 0, 20),
            'value_a' => (string) $order->id,
            'value_b' => (string) $order->order_number,
            'value_c' => (string) $user->id,
        ];

        try {
            $response = Http::asForm()->timeout(25)->post($creds['base_url'] . '/gwprocess/v4/api.php', $payload);
            $data = $response->json() ?? [];

            if ($response->successful() && strtoupper((string) ($data['status'] ?? '')) === 'SUCCESS' && ! empty($data['GatewayPageURL'])) {
                return [
                    'success' => true,
                    'checkout_url' => $data['GatewayPageURL'],
                    'tran_id' => $tranId,
                    'sessionkey' => $data['sessionkey'] ?? null,
                ];
            }

            Log::error('SSLCommerz initiatePayment failed', [
                'order_number' => $order->order_number,
                'status' => $response->status(),
                'response' => $data,
            ]);

            return [
                'success' => false,
                'message' => $data['failedreason'] ?? 'SSLCommerz could not generate payment link. Please try again.',
            ];
        } catch (\Throwable $e) {
            Log::error('SSLCommerz initiatePayment exception: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Error contacting SSLCommerz payment gateway: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Validate a transaction server-to-server using SSLCommerz Validation API.
     */
    public static function validatePayment(string $valId): array
    {
        $creds = static::resolveCredentials();

        if (empty($valId) || empty($creds['store_id']) || empty($creds['store_password'])) {
            return [
                'success' => false,
                'verified' => false,
                'message' => 'Missing validation parameters.',
            ];
        }

        try {
            $response = Http::timeout(20)->get($creds['base_url'] . '/validator/api/validationserverAPI.php', [
                'val_id' => $valId,
                'store_id' => $creds['store_id'],
                'store_passwd' => $creds['store_password'],
                'v' => 1,
                'format' => 'json',
            ]);

            if (! $response->successful()) {
                Log::error('SSLCommerz validation HTTP error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [
                    'success' => false,
                    'verified' => false,
                    'message' => 'SSLCommerz validation HTTP error: ' . $response->status(),
                ];
            }

            $data = $response->json() ?? [];
            $status = strtoupper((string) ($data['status'] ?? ''));
            $isValid = in_array($status, ['VALID', 'VALIDATED'], true);

            return [
                'success' => true,
                'verified' => $isValid,
                'status' => $status,
                'val_id' => $data['val_id'] ?? $valId,
                'tran_id' => $data['tran_id'] ?? null,
                'bank_tran_id' => $data['bank_tran_id'] ?? ($data['tran_id'] ?? $valId),
                'card_type' => $data['card_type'] ?? ($data['card_brand'] ?? 'sslcommerz'),
                'amount' => (float) ($data['amount'] ?? 0),
                'currency' => $data['currency'] ?? 'BDT',
                'value_a' => $data['value_a'] ?? null,
                'value_b' => $data['value_b'] ?? null,
                'raw' => $data,
                'message' => $isValid ? 'Payment validated via SSLCommerz.' : ($data['failedreason'] ?? 'SSLCommerz payment not valid.'),
            ];
        } catch (\Throwable $e) {
            Log::error('SSLCommerz validatePayment exception: ' . $e->getMessage());

            return [
                'success' => false,
                'verified' => false,
                'message' => 'SSLCommerz validation exception: ' . $e->getMessage(),
            ];
        }
    }
}
