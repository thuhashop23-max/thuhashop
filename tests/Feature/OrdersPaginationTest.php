<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrdersPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_browse_all_orders_across_pages_from_beginning_to_end(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '01700000001']);
        $student = User::factory()->create(['role' => User::ROLE_STUDENT, 'phone' => '01711111111']);

        $course = Course::create([
            'title' => 'HSC Physics Masterclass',
            'slug' => 'hsc-physics-masterclass',
            'instructor_id' => $admin->id,
            'price' => 1500,
            'status' => Course::STATUS_PUBLISHED,
        ]);

        // Create 35 orders with sequential timestamps
        $baseTime = now()->subDays(40);
        for ($i = 1; $i <= 35; $i++) {
            $order = Order::create([
                'order_number' => sprintf('ORD-2026-%04d', $i),
                'user_id' => $student->id,
                'course_id' => $course->id,
                'original_price' => 1500,
                'discount_amount' => 0,
                'final_amount' => 1500,
                'payment_status' => $i % 2 === 0 ? Order::PAYMENT_PAID : Order::PAYMENT_PENDING,
                'order_status' => $i % 2 === 0 ? Order::ORDER_COMPLETED : Order::ORDER_PROCESSING,
                'payment_method' => 'manual_bkash',
            ]);
            $order->timestamps = false;
            $order->created_at = $baseTime->copy()->addHours($i);
            $order->updated_at = $baseTime->copy()->addHours($i);
            $order->save();

            Payment::create([
                'order_id' => $order->id,
                'transaction_ref' => sprintf('TRX%06d', $i),
                'sender_phone' => '01711111111',
                'amount' => 1500,
                'payment_method' => 'manual_bkash',
                'status' => $i % 2 === 0 ? Payment::STATUS_APPROVED : Payment::STATUS_PENDING,
            ]);
        }

        Sanctum::actingAs($admin);

        // Page 1 (latest first): 15 items, total 35, last_page 3
        $page1 = $this->getJson('/api/admin/orders?page=1&per_page=15');
        $page1->assertOk()
            ->assertJsonPath('total', 35)
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 3)
            ->assertJsonPath('from', 1)
            ->assertJsonPath('to', 15)
            ->assertJsonPath('data.0.order_number', 'ORD-2026-0035');
        $this->assertCount(15, $page1->json('data'));

        // Page 2: next 15 items
        $page2 = $this->getJson('/api/admin/orders?page=2&per_page=15');
        $page2->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('from', 16)
            ->assertJsonPath('to', 30)
            ->assertJsonPath('data.0.order_number', 'ORD-2026-0020');
        $this->assertCount(15, $page2->json('data'));

        // Page 3: remaining 5 items down to the very first order ORD-2026-0001
        $page3 = $this->getJson('/api/admin/orders?page=3&per_page=15');
        $page3->assertOk()
            ->assertJsonPath('current_page', 3)
            ->assertJsonPath('from', 31)
            ->assertJsonPath('to', 35)
            ->assertJsonPath('data.4.order_number', 'ORD-2026-0001');
        $this->assertCount(5, $page3->json('data'));

        // Sort oldest first: starts directly from ORD-2026-0001
        $oldest = $this->getJson('/api/admin/orders?page=1&per_page=15&sort=oldest');
        $oldest->assertOk()
            ->assertJsonPath('data.0.order_number', 'ORD-2026-0001');

        // Search by Transaction Ref
        $searchTrx = $this->getJson('/api/admin/orders?search=TRX000012');
        $searchTrx->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.order_number', 'ORD-2026-0012');
    }
}
