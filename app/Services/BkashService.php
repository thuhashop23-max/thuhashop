<?php

namespace App\Services;

use App\Models\WebsiteSetting;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BkashService
{
    /**
     * bKash Tokenized Checkout Base URLs.
     */
    const LIVE_URL = 'https://tokenized.pay.bka.sh/v1.2.0-beta';
    const SANDBOX_URL = 'https://tokenized.sandbox.bka.sh/v1.2.0-beta';

    /**
     * Get active bKash settings from WebsiteSetting.
     */
    public static function getSettings(): array
    {
        $defaults = WebsiteSetting::defaultBkashSettings();
        try {
            $setting = WebsiteSetting::current();
            $saved = $setting->bkash_settings ?? [];
            return array_merge($defaults, is_array($saved) ? $saved : []);
        } catch (\Throwable $e) {
            return $defaults;
        }
    }

    /**
     * Determine active API URL, app_key, app_secret, username, and password.
     */
    public static function getActiveCredentials(?array $customSettings = null): array
    {
        $settings = $customSettings ?? static::getSettings();
        $isLive = ($settings['environment'] ?? 'sandbox') === 'live';

        $baseUrl = $isLive ? self::LIVE_URL : self::SANDBOX_URL;

        $appKey = $isLive
            ? ($settings['live_app_key'] ?? '')
            : ($settings['sandbox_app_key'] ?? '');

        $appSecret = $isLive
            ? ($settings['live_app_secret'] ?? '')
            : ($settings['sandbox_app_secret'] ?? '');

        $username = $isLive
            ? ($settings['live_username'] ?? '')
            : ($settings['sandbox_username'] ?? '');

        $password = $isLive
            ? ($settings['live_password'] ?? '')
            : ($settings['sandbox_password'] ?? '');

        return [
            'is_live' => $isLive,
            'environment' => $isLive ? 'live' : 'sandbox',
            'base_url' => rtrim(trim($baseUrl), '/'),
            'app_key' => trim($appKey),
            'app_secret' => trim($appSecret),
            'username' => trim($username),
            'password' => trim($password),
            'merchant_number' => trim($settings['merchant_number'] ?? ''),
            'display_name' => trim($settings['display_name'] ?? 'Pay with bKash (বিকাশ)'),
            'description' => trim($settings['description'] ?? 'bKash Tokenized Checkout'),
            'enabled' => (bool) ($settings['enabled'] ?? false),
        ];
    }

    /**
     * Authenticate and request id_token from bKash API.
     */
    public static function grantToken(?array $creds = null): array
    {
        $creds = $creds ?? static::getActiveCredentials();
        $baseUrl = $creds['base_url'];
        $endpoint = "{$baseUrl}/tokenized/checkout/token/grant";

        if (empty($creds['app_key']) || empty($creds['app_secret']) || empty($creds['username']) || empty($creds['password'])) {
            return [
                'success' => false,
                'message' => 'bKash credentials missing (App Key, App Secret, Username or Password not configured).',
            ];
        }

        try {
            $response = Http::timeout(25)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'username' => $creds['username'],
                    'password' => $creds['password'],
                ])
                ->post($endpoint, [
                    'app_key' => $creds['app_key'],
                    'app_secret' => $creds['app_secret'],
                ]);

            $json = $response->json();

            if (!$response->successful() || !is_array($json)) {
                Log::error('bKash grantToken HTTP failure', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'endpoint' => $endpoint,
                ]);

                return [
                    'success' => false,
                    'message' => 'bKash API HTTP error: ' . $response->status() . ' - ' . ($json['statusMessage'] ?? $response->body()),
                ];
            }

            if (($json['statusCode'] ?? null) === '0000' && !empty($json['id_token'])) {
                return [
                    'success' => true,
                    'id_token' => $json['id_token'],
                    'token_type' => $json['token_type'] ?? 'Bearer',
                    'expires_in' => $json['expires_in'] ?? 3600,
                    'refresh_token' => $json['refresh_token'] ?? null,
                ];
            }

            Log::error('bKash grantToken failed with status code', ['response' => $json]);

            return [
                'success' => false,
                'statusCode' => $json['statusCode'] ?? 'unknown',
                'message' => $json['statusMessage'] ?? 'bKash authentication failed. Please check credentials.',
            ];
        } catch (\Throwable $e) {
            Log::error('bKash grantToken exception: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Exception communicating with bKash API: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Test connection to bKash Gateway.
     */
    public static function testConnection(?array $customSettings = null): array
    {
        $creds = static::getActiveCredentials($customSettings);

        if (empty($creds['app_key']) || empty($creds['app_secret']) || empty($creds['username']) || empty($creds['password'])) {
            return [
                'success' => false,
                'message' => 'App Key, App Secret, Username এবং Password আবশ্যক। তথ্য পূরণ করে পুনরায় চেষ্টা করুন।',
            ];
        }

        $tokenResult = static::grantToken($creds);

        if (!$tokenResult['success']) {
            return [
                'success' => false,
                'message' => $tokenResult['message'],
                'environment' => $creds['environment'],
            ];
        }

        return [
            'success' => true,
            'message' => 'bKash গেটওয়ের সাথে সফলভাবে সংযোগ স্থাপিত হয়েছে! (Authentication Successful, id_token received).',
            'environment' => $creds['environment'],
            'expires_in' => $tokenResult['expires_in'] ?? 3600,
            'token_preview' => substr($tokenResult['id_token'], 0, 16) . '...',
        ];
    }

    /**
     * Create checkout payment with bKash API.
     */
    public static function createPayment(Order $order, string $callbackUrl): array
    {
        $creds = static::getActiveCredentials();

        if (!$creds['enabled']) {
            return [
                'success' => false,
                'message' => 'bKash payment gateway is currently disabled by administrator.',
            ];
        }

        $tokenRes = static::grantToken($creds);
        if (!$tokenRes['success']) {
            return [
                'success' => false,
                'message' => 'bKash authentication error: ' . $tokenRes['message'],
            ];
        }

        $idToken = $tokenRes['id_token'];
        $baseUrl = $creds['base_url'];
        $endpoint = "{$baseUrl}/tokenized/checkout/create";

        $amountFormatted = number_format((float) $order->final_amount, 2, '.', '');
        $payerReference = $order->user?->phone ?: $order->order_number;

        try {
            $response = Http::timeout(30)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => $idToken,
                    'X-APP-Key' => $creds['app_key'],
                ])
                ->post($endpoint, [
                    'mode' => '0011',
                    'payerReference' => $payerReference,
                    'callbackURL' => $callbackUrl,
                    'amount' => $amountFormatted,
                    'currency' => 'BDT',
                    'intent' => 'sale',
                    'merchantInvoiceNumber' => $order->order_number,
                ]);

            $json = $response->json();

            if (!$response->successful() || !is_array($json)) {
                Log::error('bKash createPayment HTTP error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'order' => $order->order_number,
                ]);

                return [
                    'success' => false,
                    'message' => 'bKash create payment failed with HTTP ' . $response->status(),
                ];
            }

            if (($json['statusCode'] ?? null) === '0000' && !empty($json['paymentID']) && !empty($json['bkashURL'])) {
                return [
                    'success' => true,
                    'payment_id' => $json['paymentID'],
                    'bkash_url' => $json['bkashURL'],
                    'raw' => $json,
                ];
            }

            Log::error('bKash createPayment error response', ['json' => $json, 'order' => $order->order_number]);

            return [
                'success' => false,
                'statusCode' => $json['statusCode'] ?? null,
                'message' => $json['statusMessage'] ?? 'Failed to initialize bKash checkout.',
            ];
        } catch (\Throwable $e) {
            Log::error('bKash createPayment exception: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Exception during bKash payment creation: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Execute and confirm payment with bKash API.
     */
    public static function executePayment(string $paymentId): array
    {
        $creds = static::getActiveCredentials();
        $tokenRes = static::grantToken($creds);

        if (!$tokenRes['success']) {
            return [
                'success' => false,
                'message' => 'bKash authentication error: ' . $tokenRes['message'],
            ];
        }

        $idToken = $tokenRes['id_token'];
        $baseUrl = $creds['base_url'];
        $endpoint = "{$baseUrl}/tokenized/checkout/execute";

        try {
            $response = Http::timeout(35)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => $idToken,
                    'X-APP-Key' => $creds['app_key'],
                ])
                ->post($endpoint, [
                    'paymentID' => $paymentId,
                ]);

            $json = $response->json();

            Log::info('bKash executePayment response', ['paymentID' => $paymentId, 'response' => $json]);

            if (!$response->successful() || !is_array($json)) {
                return [
                    'success' => false,
                    'message' => 'bKash execute payment HTTP error: ' . $response->status(),
                ];
            }

            if (($json['statusCode'] ?? null) === '0000' && ($json['transactionStatus'] ?? '') === 'Completed') {
                return [
                    'success' => true,
                    'trx_id' => $json['trxID'] ?? null,
                    'payment_id' => $json['paymentID'] ?? $paymentId,
                    'customer_msisdn' => $json['customerMsisdn'] ?? null,
                    'amount' => $json['amount'] ?? null,
                    'merchant_invoice_number' => $json['merchantInvoiceNumber'] ?? null,
                    'raw' => $json,
                ];
            }

            return [
                'success' => false,
                'statusCode' => $json['statusCode'] ?? null,
                'message' => $json['statusMessage'] ?? 'bKash payment execution was not successful.',
                'raw' => $json,
            ];
        } catch (\Throwable $e) {
            Log::error('bKash executePayment exception: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Exception executing bKash payment: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Query status of a payment from bKash.
     */
    public static function queryPayment(string $paymentId): array
    {
        $creds = static::getActiveCredentials();
        $tokenRes = static::grantToken($creds);

        if (!$tokenRes['success']) {
            return [
                'success' => false,
                'message' => $tokenRes['message'],
            ];
        }

        $idToken = $tokenRes['id_token'];
        $baseUrl = $creds['base_url'];
        $endpoint = "{$baseUrl}/tokenized/checkout/payment/status";

        try {
            $response = Http::timeout(25)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => $idToken,
                    'X-APP-Key' => $creds['app_key'],
                ])
                ->post($endpoint, [
                    'paymentID' => $paymentId,
                ]);

            return [
                'success' => $response->successful(),
                'data' => $response->json(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
}