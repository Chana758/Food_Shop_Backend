<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Rider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_server_calculates_the_total_and_takes_the_stock(): void
    {
        $product = $this->product(['price' => 5, 'discount_price' => 4]);
        $id      = $this->placeOrder($this->user(), $product, 2);

        $this->assertEquals(10.00, Order::find($id)->total_amount); // 2 x 4 + 2 delivery
        $this->assertSame(8, $product->fresh()->stock_quantity);
    }

    public function test_a_customer_cannot_give_themselves_a_discount(): void
    {
        $this->actingAs($this->user(), 'sanctum')->postJson('/api/orders', [
            'order_type' => 'takeaway', 'discount_amount' => 100, 'items' => [['product_id' => $this->product()->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('data.total_amount', 5);
    }

    public function test_too_little_stock_is_a_422_and_takes_nothing(): void
    {
        $product = $this->product(['stock_quantity' => 1, 'name' => 'Amok']);

        $this->actingAs($this->user(), 'sanctum')->postJson('/api/orders', [
            'order_type' => 'takeaway', 'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertStatus(422)->assertJsonPath('message', 'Insufficient stock for: Amok.');

        $this->assertSame(1, $product->fresh()->stock_quantity);
        $this->assertSame(0, Order::count());
    }

    public function test_a_product_that_is_switched_off_cannot_be_ordered(): void
    {
        $this->actingAs($this->user(), 'sanctum')->postJson('/api/orders', [
            'order_type' => 'takeaway', 'items' => [['product_id' => $this->product(['is_active' => false])->id, 'quantity' => 1]],
        ])->assertStatus(422);
    }

    public function test_cancelling_an_order_with_a_pending_payment_works_once(): void
    {
        $customer = $this->user();
        $product  = $this->product();
        $id       = $this->placeOrder($customer, $product, 3);
        $this->postJson('/api/payments', ['order_id' => $id, 'method' => 'cash'])->assertCreated();

        $this->postJson("/api/orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('rejected', Payment::first()->status);
        $this->assertSame(10, $product->fresh()->stock_quantity);

        $this->postJson("/api/orders/{$id}/cancel")->assertStatus(422);
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_only_the_owner_can_cancel_or_see_an_order(): void
    {
        $id = $this->placeOrder($this->user(), $this->product());

        $this->actingAs($this->user(), 'sanctum');
        $this->postJson("/api/orders/{$id}/cancel")->assertForbidden();
        $this->getJson("/api/orders/{$id}")->assertForbidden();
        $this->actingAs($this->user('staff'), 'sanctum')->getJson("/api/orders/{$id}")->assertOk();
    }

    public function test_staff_move_an_order_through_the_kitchen(): void
    {
        $id = $this->placeOrder($this->user(), $this->product());

        $this->actingAs($this->user('staff'), 'sanctum');
        $this->putJson("/api/admin/orders/{$id}", ['status' => 'cooking'])->assertOk()->assertJsonPath('data.status', 'cooking');
        $this->putJson("/api/admin/orders/{$id}", ['status' => 'paid'])->assertStatus(422);
        $this->actingAs($this->user(), 'sanctum')->putJson("/api/admin/orders/{$id}", ['status' => 'served'])->assertForbidden();
    }

    public function test_paid_and_cancelled_orders_keep_their_status(): void
    {
        $product = $this->product();
        $id      = $this->placeOrder($this->user(), $product, 2);
        $this->actingAs($this->user('admin'), 'sanctum');

        $this->postJson('/api/payments', ['order_id' => $id, 'method' => 'cash', 'paid_now' => true])->assertCreated();
        $this->putJson("/api/admin/orders/{$id}", ['status' => 'cancelled'])->assertStatus(422);
        $this->assertSame(8, $product->fresh()->stock_quantity);

        $other = $this->placeOrder($this->user(), $product, 2);
        $this->actingAs($this->user('admin'), 'sanctum');
        $this->putJson("/api/admin/orders/{$other}", ['status' => 'cancelled'])->assertOk();
        $this->putJson("/api/admin/orders/{$other}", ['status' => 'pending'])->assertStatus(422);
    }

    public function test_cancelling_frees_the_rider(): void
    {
        $id    = $this->placeOrder($this->user(), $this->product());
        $rider = Rider::create(['name' => 'Visal', 'phone' => '012000001', 'status' => 'available']);
        $this->actingAs($this->user('admin'), 'sanctum');

        $this->putJson("/api/admin/orders/{$id}/assign-rider", ['rider_id' => $rider->id])->assertOk();
        $this->assertSame('busy', $rider->fresh()->status);
        $this->putJson("/api/admin/orders/{$id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame('available', $rider->fresh()->status);
    }

    public function test_changing_items_keeps_the_tax(): void
    {
        $this->actingAs($this->user('admin'), 'sanctum');
        $id = $this->postJson('/api/orders', [
            'order_type' => 'takeaway', 'tax_amount' => 1, 'items' => [['product_id' => $this->product()->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        $this->putJson('/api/order-items/' . OrderItem::first()->id, ['quantity' => 2])->assertOk();
        $this->assertEquals(11.00, Order::find($id)->total_amount);
    }

    public function test_unpaid_khqr_orders_expire_but_cash_orders_stay(): void
    {
        $product = $this->product();
        $khqr    = $this->placeOrder($this->user(), $product);
        $this->postJson('/api/payments', ['order_id' => $khqr, 'method' => 'khqr', 'transaction_ref' => 'abc'])->assertCreated();
        $cash = $this->placeOrder($this->user(), $product);
        $this->postJson('/api/payments', ['order_id' => $cash, 'method' => 'cash'])->assertCreated();

        $this->travel(5)->minutes();
        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame('cancelled', Order::find($khqr)->status);
        $this->assertSame('pending', Order::find($cash)->status);
        $this->assertSame(8, $product->fresh()->stock_quantity);
    }
}
