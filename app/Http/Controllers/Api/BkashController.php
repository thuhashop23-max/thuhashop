<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProfile;
use App\Models\AffiliateSetting;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Course;
use App\Models\CourseAffiliateSetting;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\WebsiteSetting;
use App\Notifications\PaymentConfirmedNotification;
use App\Services\BkashService;
use App\Services\CoursePurchaseSmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BkashController extends Controller
{
    /**
     * Get bKash settings for admin.
     */
    public function getSettings(): JsonResponse
    {
        $settings = BkashService::getSettings();
        return response()->json($settings);
    }

    /**
     * Update bKash settings from admin panel.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'environment' => ['required', 'string', 'in:sandbox,live'],
            'live_app_key' => ['nullable', 'string', 'max:255'],
            'live_app_secret' => ['nullable', 'string', 'max:255'],
            'live_username' => ['nullable', 'string', 'max:255'],
            'live_password' => ['nullable', 'string', 'max:255'],
            'sandbox_app_key' => ['nullable', 'string', 'max:255'],
            'sandbox_app_secret' => ['nullable', 'string', 'max:255'],
            'sandbox_username' => ['nullable', 'string', 'max:255'],
            'sandbox_password' => ['nullable', 'string', 'max:255'],
            'merchant_number' => ['nullable', 'string', 'max:50'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $setting = WebsiteSetting::current();
        $currentBkash = $setting->bkash_settings ?? WebsiteSetting::defaultBkashSettings();

        // Preserve existing secrets/passwords if empty in request
        if (empty($validated['live_app_secret']) && !empty($currentBkash['live_app_secret'])) {
            $validated['live_app_secret'] = $currentBkash['live_app_secret'];
        }
        if (empty($validated['live_password']) && !empty($currentBkash['live_password'])) {
            $validated['live_password'] = $currentBkash['live_password'];
        }
        if (empty($validated['sandbox_app_secret']) && !empty($currentBkash['sandbox_app_secret'])) {
            $validated['sandbox_app_secret'] = $currentBkash['sandbox_app_secret'];
        }
        if (empty($validated['sandbox_password']) && !empty($currentBkash['sandbox_password'])) {
            $validated['sandbox_password'] = $currentBkash['sandbox_password'];
        }

        $setting->update([
            'bkash_settings' => $validated,
        ]);

        AuditLog::log('bkash_settings_updated', 'WebsiteSetting', $setting->id, null, [
            'environment' => $validated['environment'],
            'enabled' => $validated['enabled'],
            'live_username' => $validated['live_username'] ?? '',
            'sandbox_username' => $validated['sandbox_username'] ?? '',
        ]);

        return response()->json([
            'message' => 'bKash সেটিংস সফলভাবে সংরক্ষণ করা হয়েছে।',
            'settings' => $setting->fresh()->bkash_settings,
        ]);
    }

    /**
     * Test connection with bKash gateway.
     */
    public function testConnection(Request $request): JsonResponse
    {
        $params = $request->only([
            'environment',
            'live_app_key',
            'live_app_secret',
            'live_username',
            'live_password',
            'sandbox_app_key',
            'sandbox_app_secret',
            'sandbox_username',
            'sandbox_password',
            'merchant_number',
            'enabled',
        ]);

        $current = BkashService::getSettings();
        if (empty($params['live_app_secret']) && !empty($current['live_app_secret'])) {
            $params['live_app_secret'] = $current['live_app_secret'];
        }
        if (empty($params['live_password']) && !empty($current['live_password'])) {
            $params['live_password'] = $current['live_password'];
        }
        if (empty($params['sandbox_app_secret']) && !empty($current['sandbox_app_secret'])) {
            $params['sandbox_app_secret'] = $current['sandbox_app_secret'];
        }
        if (empty($params['sandbox_password']) && !empty($current['sandbox_password'])) {
            $params['sandbox_password'] = $current['sandbox_password'];
        }

        $result = BkashService::testConnection($params);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * Initiate online payment checkout with bKash.
     */
    public function initiate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'exists:courses,id'],
            'include_nexpilot' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'affiliate_code' => ['nullable', 'string', 'max:50'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
        ]);

        $user = auth()->user();
        $course = Course::with('nexpilot')->findOrFail($validated['course_id']);

        if ($course->status !== Course::STATUS_PUBLISHED) {
            return response()->json(['message' => 'Course is not available for purchase.'], 404);
        }

        if ($user->isEnrolledIn($course->id)) {
            return response()->json(['message' => 'You are already enrolled in this course.'], 422);
        }

        $includeNexPilot = (bool) ($validated['include_nexpilot'] ?? false);
        $nexpilot = $course->nexpilot;
        $nexpilotPrice = 0.0;
        $nexpilotId = null;
        if ($includeNexPilot && $nexpilot && $nexpilot->is_active) {
            $nexpilotPrice = (float) $nexpilot->price;
            $nexpilotId = $nexpilot->id;
        }

        $price = (float) $course->price;
        $courseFinalAmount = (float) $course->effective_price;
        $discountAmount = max(0, $price - $courseFinalAmount);

        // Check affiliate discount
        $affiliateProfile = null;
        $affiliateDiscount = 0.0;
        if (!empty($validated['affiliate_code'])) {
            $affiliateProfile = AffiliateProfile::where('affiliate_code', $validated['affiliate_code'])
                ->where('status', AffiliateProfile::STATUS_ACTIVE)
                ->first();

            if ($affiliateProfile && $affiliateProfile->user_id !== $user->id) {
                $courseSetting = CourseAffiliateSetting::where('course_id', $course->id)->first();
                $genSetting = AffiliateSetting::current();

                $discountType = $courseSetting && $courseSetting->is_active
                    ? $courseSetting->discount_type
                    : $genSetting->default_discount_type;

                $discountRate = $courseSetting && $courseSetting->is_active
                    ? (float) $courseSetting->discount_amount
                    : (float) $genSetting->default_discount_amount;

                if ($discountType === 'percentage') {
                    $affiliateDiscount = round(($courseFinalAmount * $discountRate) / 100, 2);
                } else {
                    $affiliateDiscount = min($courseFinalAmount, $discountRate);
                }
            } else {
                $affiliateProfile = null;
            }
        }

        $courseFinalAmount = max(0, $courseFinalAmount - $affiliateDiscount);

        // Check coupon discount
        $coupon = null;
        $couponDiscount = 0.0;
        if (!empty($validated['coupon_code'])) {
            $code = strtoupper(trim($validated['coupon_code']));
            $coupon = Coupon::where('code', $code)->first();

            if (!$coupon) {
                return response()->json([
                    'message' => 'The coupon code provided is invalid.',
                    'errors' => ['coupon_code' => ['Invalid coupon code.']],
                ], 422);
            }

            $validation = $coupon->validateForCheckout($user, $course, $courseFinalAmount);
            if (!$validation['valid']) {
                return response()->json([
                    'message' => $validation['message'],
                    'errors' => ['coupon_code' => [$validation['message']]],
                ], 422);
            }

            $couponDiscount = (float) $validation['calculated_discount'];
            $courseFinalAmount = max(0, $courseFinalAmount - $couponDiscount);
        }

        $finalAmount = max(0, $courseFinalAmount + $nexpilotPrice);

        // If amount is 0, auto-enroll directly
        if ($finalAmount <= 0) {
            $order = DB::transaction(function () use ($user, $course, $validated, $price, $discountAmount, $affiliateDiscount, $affiliateProfile, $coupon, $couponDiscount, $includeNexPilot, $nexpilotId, $nexpilotPrice) {
                $order = Order::create([
                    'order_number' => Order::generateOrderNumber(),
                    'user_id' => $user->id,
                    'affiliate_id' => $affiliateProfile ? $affiliateProfile->id : null,
                    'affiliate_code' => $affiliateProfile ? $affiliateProfile->affiliate_code : null,
                    'course_id' => $course->id,
                    'original_price' => $price,
                    'discount_amount' => $discountAmount,
                    'affiliate_discount' => $affiliateDiscount,
                    'coupon_id' => $coupon ? $coupon->id : null,
                    'coupon_code' => $coupon ? $coupon->code : null,
                    'coupon_discount' => $couponDiscount,
                    'final_amount' => 0,
                    'has_nexpilot' => $nexpilotPrice > 0 || ($includeNexPilot && $nexpilotId),
                    'nexpilot_id' => $nexpilotId,
                    'nexpilot_price' => $nexpilotPrice,
                    'payment_status' => Order::PAYMENT_PAID,
                    'order_status' => Order::ORDER_COMPLETED,
                    'payment_method' => 'free',
                    'notes' => $validated['notes'] ?? '১০০% ডিসকাউন্ট / কুপন কোড প্রয়োগে ফ্রি এনরোলমেন্ট',
                ]);

                if ($coupon) {
                    CouponUsage::create([
                        'coupon_id' => $coupon->id,
                        'user_id' => $user->id,
                        'order_id' => $order->id,
                        'discount_amount' => $couponDiscount,
                    ]);
                    $coupon->increment('times_used');
                }

                OrderItem::create([
                    'order_id' => $order->id,
                    'course_id' => $course->id,
                    'price' => 0,
                ]);

                Payment::create([
                    'order_id' => $order->id,
                    'transaction_ref' => 'FREE_' . $order->order_number,
                    'sender_phone' => $user->phone ?? '01700000000',
                    'amount' => 0,
                    'payment_method' => 'free',
                    'status' => Payment::STATUS_APPROVED,
                    'verified_at' => now(),
                    'notes' => '১০০% ডিসকাউন্ট / ফ্রি এনরোলমেন্ট অনুমোদিত',
                ]);

                Enrollment::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'course_id' => $course->id,
                    ],
                    [
                        'order_id' => $order->id,
                        'status' => Enrollment::STATUS_ACTIVE,
                        'has_nexpilot' => (bool) ($nexpilotPrice > 0 || ($includeNexPilot && $nexpilotId)),
                        'nexpilot_id' => $nexpilotId,
                        'enrolled_at' => now(),
                    ]
                );

                AuditLog::log('free_enrollment_auto_activated', 'Order', $order->id, null, [
                    'order_number' => $order->order_number,
                    'user_id' => $user->id,
                    'course_id' => $course->id,
                    'coupon_code' => $coupon?->code,
                ]);

                try {
                    $user->notify(new PaymentConfirmedNotification($order));
                } catch (\Throwable $e) {
                    Log::error('Free enrollment notification failed: ' . $e->getMessage());
                }

                try {
                    app(CoursePurchaseSmsService::class)->sendPurchaseSms($order);
                } catch (\Throwable $e) {
                    Log::error('Free enrollment SMS failed: ' . $e->getMessage());
                }

                return $order;
            });

            return response()->json([
                'success' => true,
                'is_free' => true,
                'message' => '১০০% ডিসকাউন্টে কোর্সে সফলভাবে এনরোল সম্পন্ন হয়েছে!',
                'order_number' => $order->order_number,
                'order' => $order->load(['course', 'latestPayment']),
                'redirect_url' => "/order-status/{$order->order_number}?status=success",
            ]);
        }

        // Create order and pending payment
        $order = DB::transaction(function () use ($user, $course, $validated, $price, $discountAmount, $affiliateDiscount, $affiliateProfile, $coupon, $couponDiscount, $finalAmount, $includeNexPilot, $nexpilotId, $nexpilotPrice) {
            $order = Order::create([
                'order_number' => Order::generateOrderNumber(),
                'user_id' => $user->id,
                'affiliate_id' => $affiliateProfile ? $affiliateProfile->id : null,
                'affiliate_code' => $affiliateProfile ? $affiliateProfile->affiliate_code : null,
                'course_id' => $course->id,
                'original_price' => $price,
                'discount_amount' => $discountAmount,
                'affiliate_discount' => $affiliateDiscount,
                'coupon_id' => $coupon ? $coupon->id : null,
                'coupon_code' => $coupon ? $coupon->code : null,
                'coupon_discount' => $couponDiscount,
                'final_amount' => $finalAmount,
                'has_nexpilot' => $nexpilotPrice > 0 || ($includeNexPilot && $nexpilotId),
                'nexpilot_id' => $nexpilotId,
                'nexpilot_price' => $nexpilotPrice,
                'payment_status' => Order::PAYMENT_PENDING,
                'order_status' => Order::ORDER_PROCESSING,
                'payment_method' => 'bkash',
                'notes' => $validated['notes'] ?? 'Online payment via bKash',
            ]);

            if ($coupon) {
                CouponUsage::create([
                    'coupon_id' => $coupon->id,
                    'user_id' => $user->id,
                    'order_id' => $order->id,
                    'discount_amount' => $couponDiscount,
                ]);
                $coupon->increment('times_used');
            }

            OrderItem::create([
                'order_id' => $order->id,
                'course_id' => $course->id,
                'price' => $finalAmount,
            ]);

            Payment::create([
                'order_id' => $order->id,
                'transaction_ref' => 'PENDING_' . $order->order_number,
                'sender_phone' => $user->phone ?? '01700000000',
                'amount' => $finalAmount,
                'payment_method' => 'bkash',
                'status' => Payment::STATUS_PENDING,
                'notes' => 'Awaiting bKash gateway payment',
            ]);

            return $order;
        });

        // Callback URL for bKash return
        $callbackUrl = url('/api/payment/bkash/callback');

        // Create bKash Payment
        $payResult = BkashService::createPayment($order, $callbackUrl);

        if (!$payResult['success']) {
            return response()->json([
                'message' => $payResult['message'] ?? 'Could not initialize bKash payment gateway.',
            ], 422);
        }

        // Save bKash payment reference
        if ($payment = $order->payments()->first()) {
            $payment->update([
                'transaction_ref' => 'BKASH_PID_' . $payResult['payment_id'],
            ]);
        }

        $order->update([
            'notes' => 'bKash Payment ID: ' . $payResult['payment_id'],
        ]);

        return response()->json([
            'success' => true,
            'checkout_url' => $payResult['bkash_url'],
            'order_number' => $order->order_number,
            'payment_id' => $payResult['payment_id'],
        ]);
    }

    /**
     * Handle return / callback from bKash.
     */
    public function callback(Request $request): RedirectResponse
    {
        $paymentId = $request->input('paymentID');
        $status = strtolower((string) $request->input('status', ''));

        Log::info('bKash callback received', [
            'paymentID' => $paymentId,
            'status' => $status,
            'all' => $request->all(),
        ]);

        if (empty($paymentId)) {
            return redirect('/courses?payment=failed&reason=invalid_bkash_callback');
        }

        // Locate order using payment transaction_ref
        $payment = Payment::where('transaction_ref', 'BKASH_PID_' . $paymentId)->first();
        $order = null;
        if ($payment) {
            $order = Order::with(['user', 'course', 'latestPayment', 'affiliateProfile'])->find($payment->order_id);
        }

        if (!$order) {
            $order = Order::with(['user', 'course', 'latestPayment', 'affiliateProfile'])
                ->where('notes', 'like', "%{$paymentId}%")
                ->first();
        }

        $orderNumber = $order ? $order->order_number : null;

        if ($status === 'cancel') {
            if ($order && $order->payment_status === Order::PAYMENT_PENDING) {
                $order->update(['order_status' => Order::ORDER_CANCELLED]);
            }
            return redirect($orderNumber ? "/order-status/{$orderNumber}?status=cancelled" : '/courses?payment=cancelled');
        }

        if ($status === 'failure') {
            return redirect($orderNumber ? "/order-status/{$orderNumber}?status=failed&reason=bkash_failed" : '/courses?payment=failed');
        }

        if ($status !== 'success') {
            return redirect($orderNumber ? "/order-status/{$orderNumber}?status=failed&reason=unknown_status" : '/courses?payment=failed');
        }

        // Execute payment via bKash API
        $execute = BkashService::executePayment($paymentId);

        if (!$execute['success']) {
            Log::error('bKash payment execution failed', [
                'paymentID' => $paymentId,
                'order' => $orderNumber,
                'execute' => $execute,
            ]);

            $errMsg = urlencode($execute['message'] ?? 'Payment execution failed.');
            return redirect($orderNumber ? "/order-status/{$orderNumber}?status=failed&message={$errMsg}" : "/courses?payment=failed&message={$errMsg}");
        }

        if (!$order) {
            Log::error('bKash execute succeeded but Order was not found!', [
                'paymentID' => $paymentId,
                'execute' => $execute,
            ]);
            return redirect('/?payment=success&message=Order+processed');
        }

        // Process successful payment
        $trxId = $execute['trx_id'] ?? $paymentId;
        $customerMsisdn = $execute['customer_msisdn'] ?? null;

        if ($order->payment_status !== Order::PAYMENT_PAID) {
            DB::transaction(function () use ($order, $paymentId, $trxId, $customerMsisdn, $execute) {
                $order->update([
                    'payment_status' => Order::PAYMENT_PAID,
                    'order_status' => Order::ORDER_COMPLETED,
                    'notes' => "bKash TrxID: {$trxId} | PaymentID: {$paymentId}",
                ]);

                $pay = $order->payments()->latest()->first();
                if ($pay) {
                    $pay->update([
                        'status' => Payment::STATUS_APPROVED,
                        'transaction_ref' => $trxId,
                        'sender_phone' => $customerMsisdn ?: $pay->sender_phone,
                        'verified_at' => now(),
                        'notes' => "bKash Tokenized Checkout Verified. TrxID: {$trxId}, PaymentID: {$paymentId}",
                    ]);
                }

                // Activate Enrollment
                Enrollment::updateOrCreate(
                    [
                        'user_id' => $order->user_id,
                        'course_id' => $order->course_id,
                    ],
                    [
                        'order_id' => $order->id,
                        'status' => Enrollment::STATUS_ACTIVE,
                        'has_nexpilot' => $order->has_nexpilot,
                        'nexpilot_id' => $order->nexpilot_id,
                        'enrolled_at' => now(),
                    ]
                );

                // Handle Affiliate Commission
                if ($order->affiliate_id && $order->final_amount > 0) {
                    $affiliate = AffiliateProfile::find($order->affiliate_id);
                    if ($affiliate && $affiliate->status === AffiliateProfile::STATUS_ACTIVE) {
                        $courseSetting = CourseAffiliateSetting::where('course_id', $order->course_id)->first();
                        $genSetting = AffiliateSetting::current();

                        $commType = $courseSetting && $courseSetting->is_active
                            ? $courseSetting->commission_type
                            : $genSetting->default_commission_type;

                        $commRate = $courseSetting && $courseSetting->is_active
                            ? (float) $courseSetting->commission_amount
                            : (float) $genSetting->default_commission_amount;

                        if ($commType === 'percentage') {
                            $commissionEarned = round(($order->final_amount * $commRate) / 100, 2);
                        } else {
                            $commissionEarned = min($order->final_amount, $commRate);
                        }

                        if ($commissionEarned > 0) {
                            AffiliateCommission::create([
                                'affiliate_id' => $affiliate->id,
                                'order_id' => $order->id,
                                'course_id' => $order->course_id,
                                'order_amount' => $order->final_amount,
                                'commission_rate' => $commRate,
                                'commission_type' => $commType,
                                'commission_amount' => $commissionEarned,
                                'status' => AffiliateCommission::STATUS_PENDING,
                            ]);
                        }
                    }
                }

                AuditLog::log('bkash_payment_completed', 'Order', $order->id, null, [
                    'order_number' => $order->order_number,
                    'user_id' => $order->user_id,
                    'amount' => $order->final_amount,
                    'trx_id' => $trxId,
                    'payment_id' => $paymentId,
                    'customer_msisdn' => $customerMsisdn,
                ]);

                try {
                    $order->user->notify(new PaymentConfirmedNotification($order));
                } catch (\Throwable $e) {
                    Log::error('bKash notification failed: ' . $e->getMessage());
                }

                try {
                    app(CoursePurchaseSmsService::class)->sendPurchaseSms($order);
                } catch (\Throwable $e) {
                    Log::error('bKash SMS notification failed: ' . $e->getMessage());
                }
            });
        }

        return redirect("/order-status/{$order->order_number}?status=success&trx_id={$trxId}");
    }
}