<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Contact;
use App\Models\Reservation;
use App\Models\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShopTest extends TestCase
{
    use RefreshDatabase;

    public function test_ping_answers_for_the_keep_alive_pinger(): void
    {
        $this->getJson('/api/ping')->assertOk()->assertJson(['status' => 'ok', 'db' => 'ok'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_guests_see_and_search_active_products_only(): void
    {
        $this->product(['name' => 'Amok Trey']);
        $this->product(['name' => 'Amok Old', 'is_active' => false]);

        $this->getJson('/api/products')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/products?include_inactive=1')->assertJsonPath('data.total', 1);
        $this->getJson('/api/search?q=amok')->assertOk()->assertJsonPath('data.products.total', 1);
        $this->actingAs($this->user('admin'), 'sanctum')->getJson('/api/products?include_inactive=1')->assertJsonPath('data.total', 2);
    }

    public function test_missing_rows_are_404_and_bad_input_is_422(): void
    {
        $this->actingAs($this->user('admin'), 'sanctum');
        $this->getJson('/api/admin/contacts/999')->assertNotFound();
        $this->getJson('/api/reservations/999')->assertNotFound();
        $this->postJson('/api/categories', ['name' => ''])->assertStatus(422)->assertJsonValidationErrors(['name', 'slug']);
    }

    public function test_a_product_in_old_orders_stays_in_the_trash(): void
    {
        $product = $this->product();
        $this->placeOrder($this->user(), $product);
        $this->actingAs($this->user('admin'), 'sanctum');

        $this->deleteJson("/api/products/{$product->id}")->assertOk();
        $this->deleteJson("/api/products/{$product->id}/force-delete")->assertStatus(422);
        $this->getJson('/api/admin/orders')->assertJsonPath('data.data.0.items.0.product.name', $product->name);
    }

    public function test_login_logout_and_blocked_accounts(): void
    {
        $user  = $this->user();
        $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'Password1'])->assertOk()->json('access_token');
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->assertSame(0, $user->tokens()->count());

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
        $user->update(['status' => 'blocked']);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'Password1'])->assertForbidden();
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/login', ['email' => 'a@example.com', 'password' => 'x'])->assertUnauthorized();
        }
        $this->postJson('/api/login', ['email' => 'a@example.com', 'password' => 'x'])->assertStatus(429);
        $this->postJson('/api/contacts', ['name' => 'A', 'email' => 'a@example.com', 'message' => 'Hi'])->assertCreated();
    }

    public function test_staff_pages_cannot_touch_admins_and_accounts_with_orders_stay(): void
    {
        $admin = $this->user('admin');
        $buyer = $this->user();
        $this->placeOrder($buyer, $this->product());
        $this->actingAs($this->user('admin'), 'sanctum');

        $this->deleteJson("/api/admin/staff/{$admin->id}")->assertNotFound();
        $this->putJson("/api/admin/staff/{$admin->id}", ['name' => 'x', 'email' => 'x@example.com'])->assertNotFound();
        $this->deleteJson("/api/admin/customers/{$buyer->id}")->assertStatus(422);
        $this->deleteJson('/api/admin/customers/' . $this->user()->id)->assertOk();
    }

    public function test_a_contact_message_remembers_the_customer(): void
    {
        $customer = $this->user();
        $this->withToken($customer->createToken('t')->plainTextToken)
            ->postJson('/api/contacts', ['name' => 'Dara', 'email' => 'dara@example.com', 'message' => 'Hi'])->assertCreated();
        $this->assertSame($customer->id, Contact::first()->user_id);
    }

    public function test_my_reviews(): void
    {
        $product = $this->product();
        $this->actingAs($this->user(), 'sanctum')->postJson('/api/reviews', ['product_id' => $product->id, 'rating' => 5])->assertCreated();
        $this->getJson('/api/reviews/my')->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_reservations_use_cambodian_time_and_never_overlap(): void
    {
        $table = Table::create(['name' => 'Table 1', 'capacity' => 4, 'status' => 'available']);
        $day   = now()->addDays(2)->format('Y-m-d');
        $book  = fn (string $time, int $guests = 2) => $this->postJson('/api/reservations', [
            'table_id' => $table->id, 'guest_count' => $guests, 'reserved_at' => "{$day}T{$time}:00",
        ]);
        $this->actingAs($this->user(), 'sanctum');

        $book('18:00')->assertCreated()->assertJsonPath('data.reserved_at', "{$day}T11:00:00.000000Z"); // UTC+7
        $book('19:30')->assertStatus(409);
        $book('16:30')->assertStatus(409);
        $book('20:00')->assertCreated();
        $book('12:00', 5)->assertStatus(422);

        $id = Reservation::first()->id;
        $this->actingAs($this->user('admin'), 'sanctum')->putJson("/api/admin/reservations/{$id}/confirm")->assertOk();
    }

    public function test_settings_and_favourites(): void
    {
        $product = $this->product();
        $this->actingAs($this->user('admin'), 'sanctum');
        $this->putJson('/api/admin/settings', ['restaurant_name' => 'Khmer-Fresh 2', 'dark_mode' => true])->assertOk();
        $this->getJson('/api/admin/settings')->assertJsonPath('data.restaurant_name', 'Khmer-Fresh 2')->assertJsonPath('data.dark_mode', true);
        $this->postJson('/api/favorites', ['product_id' => $product->id])->assertCreated();
        $this->getJson('/api/admin/favorites')->assertOk();
        $this->getJson('/api/admin/dashboard-stats')->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(1, Category::count());
    }
}
