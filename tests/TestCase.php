<?php

namespace Tests;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    private static int $number = 0;

    protected function user(string $role = 'customer', array $with = []): User
    {
        $n = ++self::$number;

        return User::create($with + [
            'name' => ucfirst($role) . " {$n}", 'email' => "{$role}{$n}@example.com", 'phone' => '012000000',
            'password' => 'Password1', 'role' => $role, 'status' => 'active',
        ])->fresh();
    }

    protected function product(array $with = []): Product
    {
        $n = ++self::$number;
        $category = Category::firstOrCreate(['slug' => 'main-dish'], ['name' => 'Main Dish']);

        return Product::create($with + [
            'name' => "Dish {$n}", 'slug' => "dish-{$n}", 'price' => 5, 'stock_quantity' => 10,
            'is_active' => true, 'category_id' => $category->id,
        ])->fresh();
    }

    /** A customer's delivery order through the API. */
    protected function placeOrder(User $customer, Product $product, int $quantity = 2): int
    {
        return $this->actingAs($customer, 'sanctum')->postJson('/api/orders', [
            'order_type' => 'delivery', 'customer_name' => 'Dara', 'customer_phone' => '012000000',
            'delivery_address' => 'Street 271', 'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
        ])->assertCreated()->json('data.id');
    }
}
