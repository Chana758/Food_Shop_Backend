<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\Rider;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_data_is_added_once(): void
    {
        $this->seed(DemoSeeder::class);
        $orders = Order::count();
        $product = Product::orderBy('id')->first();
        $product->update(['price' => 9]);
        $this->seed(DemoSeeder::class);

        $this->assertSame(93, Product::count());
        $this->assertSame($orders, Order::count());
        $this->assertEquals(9, $product->fresh()->price);
        $this->getJson('/api/products?per_page=100')->assertOk()->assertJsonPath('data.total', 93);
    }

    public function test_new_dishes_reach_a_demo_that_already_runs(): void
    {
        $this->seed(DemoSeeder::class);
        $orders = Order::count();
        OrderItem::query()->delete();
        Review::query()->delete();
        Product::where('image', 'not like', 'products/demo/%')->forceDelete();
        Category::doesntHave('products')->forceDelete();
        $this->assertSame([32, 4], [Product::count(), Category::count()]);

        $this->seed(DemoSeeder::class);

        $this->assertSame(93, Product::count());
        $this->assertSame(8, Category::count());
        $this->assertSame($orders, Order::count());
    }

    public function test_a_real_menu_is_left_alone(): void
    {
        Category::create(['name' => 'Pizza', 'slug' => 'pizza'])->products()->create(['name' => 'Margherita', 'slug' => 'margherita', 'price' => 8, 'stock_quantity' => 5]);

        $this->seed(DemoSeeder::class);

        $this->assertSame(1, Product::count());
        $this->assertSame(1, Category::count());
    }

    public function test_the_demo_admin_can_look_and_edit_but_not_delete_or_export(): void
    {
        $this->seed(DemoSeeder::class);
        $this->actingAs(User::where('email', 'demo-admin@example.com')->first(), 'sanctum');
        $product = Product::first();

        foreach (['dashboard-stats', 'orders', 'orders/stats', 'payments', 'payments/stats', 'customers', 'staff', 'settings', 'contacts', 'reservations', 'reviews', 'riders', 'backups', 'products/trashed'] as $page) {
            $this->getJson("/api/admin/{$page}")->assertOk();
        }
        $this->putJson("/api/products/{$product->id}", ['price' => 3])->assertOk();

        $this->deleteJson("/api/products/{$product->id}")->assertForbidden()->assertJsonPath('code', 'demo_account');
        $this->postJson('/api/admin/backups')->assertForbidden();
        $this->getJson('/api/admin/backups/x.zip/download')->assertForbidden();
        $this->putJson('/api/admin/settings', ['restaurant_name' => 'x'])->assertForbidden();
        $this->postJson('/api/admin/staff', ['name' => 'x'])->assertForbidden();
        $this->deleteJson('/api/admin/riders/' . Rider::first()->id)->assertForbidden();
        $this->putJson('/api/user/password', ['current_password' => 'DemoAdmin@2026', 'password' => 'Password2', 'password_confirmation' => 'Password2'])->assertForbidden();
    }

    public function test_the_demo_customer_keeps_their_own_cart_and_favourites(): void
    {
        $this->seed(DemoSeeder::class);
        $this->actingAs(User::where('email', 'demo-user@example.com')->first(), 'sanctum');
        $this->postJson('/api/favorites', ['product_id' => Product::first()->id])->assertCreated();
        $this->deleteJson('/api/favorites/' . Product::first()->id)->assertOk();
        $this->getJson('/api/orders')->assertOk();
    }
}
