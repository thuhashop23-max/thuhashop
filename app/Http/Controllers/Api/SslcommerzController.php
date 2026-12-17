<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProfile;
use App\Models\AffiliateSetting;
use App\Models\AuditLog;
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
use App\Services\CoursePurchaseSmsService;
use App\Services\SslcommerzService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SslcommerzController extends Controller
{
    /**
     * Get SSLCommerz settings for admin without returning raw passwords if unnecessary.
     */
    public function getSettings(): JsonResponse
    {
        return response()->json(SslcommerzService::getSettings());
    }

    /**
     * Update SSLCommerz settings from admin panel.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'environment' => ['required', 'string', 'in:sandbox,live'],
            'live_store_id' => ['nullable', 'string', 'max:255'],
            'live_store_password' => ['nullable', 'string', 'max:255'],
            'sandbox_store_id' => ['nullable', 'string', 'max:255'],
            'sandbox_store_password' => ['nullable', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $setting = WebsiteSetting::current();
        $current = $setting->sslcommerz_settings ?? WebsiteSetting::defaultSslcommerzSettings();

        if (empty($validated['live_store_password']) && ! empty($current['live_store_password'])) {
            $validated['live_store_password'] = $current['live_store_password'];
        }
        if (empty($validated['sandbox_store_password']) && ! empty($current['sandbox_store_password'])) {
            $validated['sandbox_store_password'] = $current['sandbox_store_password'];
        }

        $setting->update([
            'sslcommerz_settings' => $validated,
        ]);

        AuditLog::log('sslcommerz_settings_updated', 'WebsiteSetting', $setting->id, null, [
            'environment' => $validated['environment'],
            'enabled' => $validated['enabled'],
            'live_store_id' => $validated['live_store_id'] ?? null,
            'sandbox_store_id' => $validated['sandbox_store_id'] ?? null,
        ]);

        return response()->json([
            'message' => 'SSLCommerz সেটিংস সফলভাবে সংরক্ষণ করা হয়েছে।',
            'settings' => $setting->fresh()->sslcommerz_settings,
        ]);
    }

    /**
     * Test connection with SSLCommerz gateway.
     */
    public function testConnection(Request $request): JsonResponse
    {
        $params = $request->only([
            'environment',
            'live_store_id',
            'live_store_password',
            'sandbox_store_id',
            'sandbox_store_password',
        ]);

        $result = SslcommerzService::testConnection($params);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * Initiate online payment checkout with SSLCommerz.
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
        if (! empty($validated['affiliate_code'])) {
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
        if (! empty($validated['coupon_code'])) {
            $code = strtoupper(trim($validated['coupon_code']));
            $coupon = Coupon::where('code', $code)->first();

            if (! $coupon) {
                return response()->json([
                    'message' => 'The coupon code provided is invalid.',
                    'errors' => ['coupon_code' => ['Invalid coupon code.']],
                ], 422);
            }

            $validation = $coupon->validateForCheckout($user, $course, $courseFinalAmount);
            if (! $validation['valid']) {
                return response()->json([
                    'message' => $validation['message'],
                    'errors' => ['coupon_code' => [$validation['message']]],
                ], 422);
            }

            $couponDiscount = (float) $validation['calculated_discount'];
            $courseFinalAmount = max(0, $courseFinalAmount - $couponDiscount);
        }

        $finalAmount = max(0, $courseFinalAmount + $nexpilotPrice);

        // Free order (100% coupon / discount / free course)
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

        // Create pending Order + Payment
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
                'payment_method' => 'sslcommerz',
                'notes' => $validated['notes'] ?? 'Online payment via SSLCommerz',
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
                'payment_method' => 'sslcommerz',
                'status' => Payment::STATUS_PENDING,
                'notes' => 'Awaiting SSLCommerz gateway payment',
            ]);

            return $order;
        });

        $payResult = SslcommerzService::initiatePayment($order, $user);

        if (! $payResult['success']) {
            return response()->json([
                'message' => $payResult['message'] ?? 'Could not initialize SSLCommerz gateway.',
            ], 422);
        }

        if ($payment = $order->payments()->first()) {
            $payment->update([
                'transaction_ref' => $payResult['tran_id'],
            ]);
        }

        $order->update([
            'notes' => 'SSLCommerz Tran ID: ' . $payResult['tran_id'],
        ]);

        return response()->json([
            'success' => true,
            'checkout_url' => $payResult['checkout_url'],
            'order_number' => $order->order_number,
            'tran_id' => $payResult['tran_id'],
        ]);
    }

    /**
     * Handle SSLCommerz success redirect & server-to-server validation.
     */
    public function success(Request $request): RedirectResponse
    {
        $valId = (string) ($request->input('val_id') ?? '');
        $tranId = (string) ($request->input('tran_id') ?? '');

        Log::info('SSLCommerz success callback received', [
            'tran_id' => $tranId,
            'val_id' => $valId,
            'value_a' => $request->input('value_a'),
            'value_b' => $request->input('value_b'),
        ]);

        $order = $this->resolveOrderFromCallback($request);
        if (! $order) {
            return redirect('/?payment=failed&reason=order_not_found');
        }

        if (empty($valId)) {
            return redirect("/order-status/{$order->order_number}?status=failed&message=" . urlencode('Invalid SSLCommerz validation token.'));
        }

        $verify = SslcommerzService::validatePayment($valId);

        if ($verify['success'] && $verify['verified'] && (float) $verify['amount'] >= ((float) $order->final_amount - 1.0)) {
            $this->finalizePaidOrder($order, $verify);
            $trx = urlencode((string) ($verify['bank_tran_id'] ?? $tranId ?: $valId));

            return redirect("/order-status/{$order->order_number}?status=success&trx_id={$trx}");
        }

        if ($order->payment_status !== Order::PAYMENT_PAID) {
            $order->update([
                'payment_status' => Order::PAYMENT_FAILED,
                'order_status' => Order::ORDER_CANCELLED,
            ]);
            if ($payment = $order->payments()->latest()->first()) {
                $payment->update([
                    'status' => Payment::STATUS_REJECTED,
                    'notes' => $verify['message'] ?? 'SSLCommerz validation failed',
                ]);
            }
        }

        $errMsg = urlencode((string) ($verify['message'] ?? 'পেমেন্ট ভেরিফাই করতে ব্যর্থ হয়েছে।'));

        return redirect("/order-status/{$order->order_number}?status=failed&message={$errMsg}");
    }

    /**
     * Handle SSLCommerz IPN webhook (server-to-server async notification).
     */
    public function ipn(Request $request): JsonResponse
    {
        $valId = (string) ($request->input('val_id') ?? '');
        $order = $this->resolveOrderFromCallback($request);

        if (! $order || empty($valId)) {
            return response()->json(['status' => 'ignored'], 200);
        }

        $verify = SslcommerzService::validatePayment($valId);
        if ($verify['success'] && $verify['verified'] && (float) $verify['amount'] >= ((float) $order->final_amount - 1.0)) {
            $this->finalizePaidOrder($order, $verify);

            return response()->json(['status' => 'validated']);
        }

        return response()->json(['status' => 'failed'], 200);
    }

    /**
     * Handle SSLCommerz fail redirect.
     */
    public function fail(Request $request): RedirectResponse
    {
        $order = $this->resolveOrderFromCallback($request);
        if ($order) {
            if ($order->payment_status === Order::PAYMENT_PENDING) {
                $order->update([
                    'payment_status' => Order::PAYMENT_FAILED,
                    'order_status' => Order::ORDER_CANCELLED,
                    'notes' => 'Payment failed on SSLCommerz gateway.',
                ]);
                if ($payment = $order->payments()->latest()->first()) {
                    $payment->update([
                        'status' => Payment::STATUS_REJECTED,
                        'notes' => (string) ($request->input('error') ?: 'SSLCommerz payment failed'),
                    ]);
                }
            }

            return redirect("/order-status/{$order->order_number}?status=failed");
        }

        return redirect('/courses?payment=failed');
    }

    /**
     * Handle SSLCommerz cancel redirect.
     */
    public function cancel(Request $request): RedirectResponse
    {
        $order = $this->resolveOrderFromCallback($request);
        if ($order) {
            if ($order->payment_status === Order::PAYMENT_PENDING) {
                $order->update([
                    'payment_status' => Order::PAYMENT_CANCELLED,
                    'order_status' => Order::ORDER_CANCELLED,
                    'notes' => 'Payment cancelled by user on SSLCommerz gateway.',
                ]);
                if ($payment = $order->payments()->latest()->first()) {
                    $payment->update([
                        'status' => Payment::STATUS_REJECTED,
                        'notes' => 'Cancelled by user on SSLCommerz',
                    ]);
                }
            }

            return redirect("/order-status/{$order->order_number}?status=cancelled");
        }

        return redirect('/courses?payment=cancelled');
    }

    protected function resolveOrderFromCallback(Request $request): ?Order
    {
        $orderId = $request->input('value_a');
        $orderNumber = $request->input('value_b');
        $tranId = $request->input('tran_id');

        if (! empty($orderId)) {
            $order = Order::with(['user', 'course', 'latestPayment', 'affiliateProfile'])->find($orderId);
            if ($order) {
                return $order;
            }
        }

        if (! empty($orderNumber)) {
            $order = Order::with(['user', 'course', 'latestPayment', 'affiliateProfile'])
                ->where('order_number', $orderNumber)
                ->first();
            if ($order) {
                return $order;
            }
        }

        if (! empty($tranId)) {
            $payment = Payment::where('transaction_ref', $tranId)->first();
            if ($payment) {
                return Order::with(['user', 'course', 'latestPayment', 'affiliateProfile'])->find($payment->order_id);
            }
        }

        return null;
    }

    protected function finalizePaidOrder(Order $order, array $verify): void
    {
        if ($order->payment_status === Order::PAYMENT_PAID) {
            return;
        }

        DB::transaction(function () use ($order, $verify) {
            $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->first();
            if (! $lockedOrder || $lockedOrder->payment_status === Order::PAYMENT_PAID) {
                return;
            }

            $lockedOrder->update([
                'payment_status' => Order::PAYMENT_PAID,
                'order_status' => Order::ORDER_COMPLETED,
            ]);

            $payment = $lockedOrder->payments()->latest()->first();
            $bankTrx = (string) ($verify['bank_tran_id'] ?? ($verify['tran_id'] ?? $verify['val_id']));
            $methodName = (string) ($verify['card_type'] ?? 'sslcommerz');

            if ($payment) {
                $payment->update([
                    'status' => Payment::STATUS_APPROVED,
                    'transaction_ref' => $bankTrx,
                    'verified_at' => now(),
                    'notes' => "Verified via SSLCommerz. Method: {$methodName}. Trx: {$bankTrx}",
                ]);
            }

            Enrollment::updateOrCreate(
                [
                    'user_id' => $lockedOrder->user_id,
                    'course_id' => $lockedOrder->course_id,
                ],
                [
                    'order_id' => $lockedOrder->id,
                    'status' => Enrollment::STATUS_ACTIVE,
                    'has_nexpilot' => (bool) $lockedOrder->has_nexpilot,
                    'nexpilot_id' => $lockedOrder->nexpilot_id,
                    'enrolled_at' => now(),
                ]
            );

            if ($lockedOrder->affiliate_id && $lockedOrder->affiliateProfile) {
                $affiliate = $lockedOrder->affiliateProfile;
                if ($affiliate->status === AffiliateProfile::STATUS_ACTIVE && $affiliate->user_id !== $lockedOrder->user_id) {
                    $courseSetting = CourseAffiliateSetting::where('course_id', $lockedOrder->course_id)->first();
                    $genSetting = AffiliateSetting::current();

                    $commType = $courseSetting && $courseSetting->is_active
                        ? $courseSetting->commission_type
                        : $genSetting->default_commission_type;

                    $commRate = $courseSetting && $courseSetting->is_active
                        ? (float) $courseSetting->commission_amount
                        : (float) $genSetting->default_commission_amount;

                    $commAmount = $commType === 'percentage'
                        ? round(($lockedOrder->final_amount * $commRate) / 100, 2)
                        : (float) $commRate;

                    if ($commAmount > 0) {
                        AffiliateCommission::firstOrCreate(
                            [
                                'order_id' => $lockedOrder->id,
                                'affiliate_id' => $affiliate->id,
                            ],
                            [
                                'course_id' => $lockedOrder->course_id,
                                'buyer_id' => $lockedOrder->user_id,
                                'order_amount' => $lockedOrder->final_amount,
                                'discount_given' => $lockedOrder->affiliate_discount ?? 0,
                                'commission_type' => $commType,
                                'commission_rate' => $commRate,
                                'commission_amount' => $commAmount,
                                'status' => AffiliateCommission::STATUS_APPROVED,
                            ]
                        );

                        $affiliate->balance += $commAmount;
                        $affiliate->total_earned += $commAmount;
                        $affiliate->save();
                    }
                }
            }

            AuditLog::log('sslcommerz_payment_confirmed', 'Order', $lockedOrder->id, null, [
                'order_number' => $lockedOrder->order_number,
                'amount' => $lockedOrder->final_amount,
                'bank_tran_id' => $bankTrx,
                'method' => $methodName,
            ]);

            try {
                $lockedOrder->user->notify(new PaymentConfirmedNotification($lockedOrder));
            } catch (\Throwable $e) {
                Log::error('Notification failed: ' . $e->getMessage());
            }

            try {
                app(CoursePurchaseSmsService::class)->sendPurchaseSms($lockedOrder);
            } catch (\Throwable $e) {
                Log::error('Auto SMS Push failed: ' . $e->getMessage());
            }
        });
    }
}
