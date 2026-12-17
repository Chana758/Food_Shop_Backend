<?php

namespace Tests\Feature;

use App\Events\OrderPaid;
use App\Models\Order;
use App\Models\Payment;
use App\Services\BakongService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    /** Bakong answers with this payment (null = not paid yet). */
    private function bakong(?array $payment): void
    {
        config(['services.bakong.account_id' => 'shop@bank']);
        $this->partialMock(BakongService::class, fn ($mock) => $mock->shouldReceive('findPayment')->andReturn($payment));
    }

    private function khqrOrder(array $with = []): array
    {
        return $with + [
            'order_type' => 'takeaway', 'transaction_ref' => 'md5-1',
            'items' => [['product_id' => $this->product(['price' => 5])->id, 'quantity' => 2]],
        ];
    }

    public function test_khqr_makes_one_paid_order_when_the_money_arrives(): void
    {
        $customer = $this->user();
        $body     = $this->khqrOrder();
        $this->actingAs($customer, 'sanctum');

        $this->bakong(['amount' => 10, 'currency' => 'USD', 'toAccountId' => 'shop@bank']);
        $this->postJson('/api/orders/khqr', $body)->assertCreated()->assertJson(['paid' => true]);
        $this->postJson('/api/orders/khqr', $body)->assertOk()->assertJson(['paid' => true]);
        $this->assertSame(1, Order::count());
        $this->assertSame('paid', Payment::first()->status);

        // Another customer can't use the same payment
        $this->actingAs($this->user(), 'sanctum')->postJson('/api/orders/khqr', $body)->assertForbidden();
    }

    public function test_khqr_waits_while_bakong_has_no_payment(): void
    {
        // No token in the tests (and on the demo), so nothing can be confirmed
        $this->actingAs($this->user(), 'sanctum')->postJson('/api/orders/khqr', $this->khqrOrder())
            ->assertOk()->assertJson(['paid' => false]);
        $this->assertSame(0, Order::count());
    }

    /** @dataProvider wrongPayments */
    public function test_khqr_refuses_a_wrong_payment(array $payment): void
    {
        $this->bakong($payment);
        $this->actingAs($this->user(), 'sanctum')->postJson('/api/orders/khqr', $this->khqrOrder())
            ->assertOk()->assertJson(['paid' => false]);
        $this->assertSame(0, Order::count());
    }

    public static function wrongPayments(): array
    {
        return [
            'too little'      => [['amount' => 1, 'currency' => 'USD', 'toAccountId' => 'shop@bank']],
            'riel'            => [['amount' => 10, 'currency' => 'KHR', 'toAccountId' => 'shop@bank']],
            'another account' => [['amount' => 10, 'currency' => 'USD', 'toAccountId' => 'thief@bank']],
        ];
    }

    public function test_a_payment_is_saved_when_the_live_update_fails(): void
    {
        Event::listen(OrderPaid::class, fn () => throw new \RuntimeException('Reverb is down'));
        $id = $this->placeOrder($this->user(), $this->product());

        $this->actingAs($this->user('staff'), 'sanctum')
            ->postJson('/api/payments', ['order_id' => $id, 'method' => 'cash', 'paid_now' => true])->assertCreated();
        $this->assertSame('paid', Order::find($id)->status);
    }

    public function test_rejecting_a_payment_gives_the_stock_back(): void
    {
        $product = $this->product();
        $id      = $this->placeOrder($this->user(), $product, 4);
        $this->postJson('/api/payments', ['order_id' => $id, 'method' => 'cash'])->assertCreated();

        $this->actingAs($this->user('admin'), 'sanctum')->putJson('/api/admin/payments/' . Payment::first()->id . '/reject')->assertOk();
        $this->assertSame('cancelled', Order::find($id)->status);
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_confirm_then_refund(): void
    {
        $id = $this->placeOrder($this->user(), $this->product());
        $this->postJson('/api/payments', ['order_id' => $id, 'method' => 'cash'])->assertCreated();
        $payment = Payment::first()->id;
        $this->actingAs($this->user('admin'), 'sanctum');

        $this->putJson("/api/admin/payments/{$payment}/confirm")->assertOk()->assertJsonPath('data.status', 'paid');
        $this->putJson("/api/admin/payments/{$payment}/confirm")->assertStatus(422);
        $this->putJson("/api/admin/payments/{$payment}/refund")->assertOk();
        $this->assertSame('refunded', Order::find($id)->status);
        $this->postJson("/api/payments/{$payment}/check-status")->assertOk()->assertJson(['paid' => false]);
    }

    public function test_a_cancelled_order_cannot_be_paid(): void
    {
        $id = $this->placeOrder($this->user(), $this->product());
        $this->postJson("/api/orders/{$id}/cancel")->assertOk();
        $this->postJson('/api/payments', ['order_id' => $id, 'method' => 'cash'])->assertStatus(422);
    }
}
