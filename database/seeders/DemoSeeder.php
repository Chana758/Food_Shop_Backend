<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Contact;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Rider;
use App\Models\Table;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demo restaurant: menu, tables, riders and a month of invented orders. The server runs it on
 * every start when DEMO_MODE is on (docker/start.sh). On a demo that already runs it only adds
 * the dishes that are new in demo/catalog.json; a menu of your own is never touched.
 *
 * php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    private const PEOPLE = [
        ['Sok Dara', 'Demo House 12, Street 271, Phnom Penh'],
        ['Chan Sophea', 'Demo House 8, Street 163, Phnom Penh'],
        ['Kim Rithy', 'Demo House 45, Street 2004, Phnom Penh'],
        ['Lim Bopha', 'Demo House 77, Street 598, Phnom Penh'],
        ['Heng Vuthy', 'Demo House 21, Monivong Blvd, Phnom Penh'],
    ];

    public function run(): void
    {
        $this->call(DemoUserSeeder::class);

        if (Product::withTrashed()->exists()) {
            if (Product::withTrashed()->where('image', 'like', 'products/demo/%')->exists()) {
                DB::transaction(fn () => $this->menu());
            }

            return;
        }

        DB::transaction(function () {
            mt_srand(2026); // the same demo every time

            $this->menu();
            foreach ([2, 2, 4, 4, 4, 6, 6, 8] as $i => $seats) {
                Table::create(['name' => 'Table ' . ($i + 1), 'capacity' => $seats, 'status' => 'available']);
            }
            foreach ([['Chea Visal', 'Motorbike'], ['Noun Piseth', 'Motorbike'], ['Ros Makara', 'Tuk-tuk']] as $i => [$name, $vehicle]) {
                Rider::create(['name' => $name, 'phone' => "01200001{$i}", 'vehicle_type' => $vehicle, 'status' => 'available']);
            }

            $customers = $this->customers();
            $this->orders($customers);
            $this->guests($customers);
        });
    }

    private function menu(): void
    {
        $slugs = Product::withTrashed()->pluck('slug')->flip();
        $skus  = Product::withTrashed()->pluck('sku')->filter()->flip();

        $categories = json_decode(file_get_contents(__DIR__ . '/demo/catalog.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach ($categories as $row) {
            $category = Category::withTrashed()->firstOrCreate(
                ['slug' => $row['slug']],
                ['name' => $row['name'], 'image' => $row['image'], 'description' => $row['description']]
            );

            foreach ($row['products'] as $n => $product) {
                $sku = strtoupper(substr($row['slug'], 0, 4)) . '-' . str_pad((string) ($n + 1), 3, '0', STR_PAD_LEFT);

                if (! $slugs->has($product['slug']) && ! $skus->has($sku)) {
                    $category->products()->create($product + ['sku' => $sku, 'is_active' => true]);
                }
            }
        }
    }

    /** @return array<int, array{User, string}> */
    private function customers(): array
    {
        $customers = [[User::where('email', 'demo-user@example.com')->firstOrFail(), 'Demo House 1, Street 271, Phnom Penh']];

        foreach (self::PEOPLE as $i => [$name, $address]) {
            $customers[] = [User::firstOrCreate(['email' => Str::slug($name, '.') . '@example.com'], [
                'name' => $name, 'phone' => "01200000{$i}", 'password' => Str::random(40), 'role' => 'customer', 'status' => 'active',
            ]), $address];
        }

        return $customers;
    }

    /** 45 orders over the last 30 days: the old ones paid, today's still waiting, cooking or on the way. */
    private function orders(array $customers): void
    {
        $products = Product::where('stock_quantity', '>', 0)->orderBy('id')->get()->all();
        $tables   = Table::pluck('id')->all();
        $riders   = Rider::orderBy('id')->get();
        $staff    = User::where('email', 'demo-staff@example.com')->firstOrFail();

        for ($n = 0; $n < 45; $n++) {
            $live   = $n >= 39; // the last six are from today
            $placed = $live
                ? now()->subMinutes((45 - $n) * 9)
                : now()->subDays(30 - intdiv($n * 30, 39))->setTime(mt_rand(7, 20), mt_rand(0, 59));

            [$customer, $address] = $customers[$n % count($customers)];
            $type   = ['dine-in', 'delivery', 'takeaway'][($n + intdiv($n, 6)) % 3];
            $status = match (true) {
                $live        => ['pending', 'cooking', 'served', 'pending', 'paid', 'cooking'][$n - 39],
                $n % 13 === 5 => 'cancelled',
                default      => 'paid',
            };

            $lines = [];
            foreach ((array) array_rand($products, mt_rand(1, 3)) as $key) {
                $quantity = mt_rand(1, 3);
                $price    = $products[$key]->final_price;
                $lines[]  = ['product_id' => $products[$key]->id, 'price' => $price, 'quantity' => $quantity, 'subtotal' => round($price * $quantity, 2)];
            }
            $subtotal = array_sum(array_column($lines, 'subtotal'));
            $delivery = $type === 'delivery' && $subtotal < config('pricing.free_delivery_threshold') ? config('pricing.delivery_fee') : 0;

            $onTheWay = $type === 'delivery' && $live && $status !== 'pending';
            $order    = new Order([
                'user_id'          => $type === 'delivery' ? $customer->id : $staff->id,
                'table_id'         => $type === 'dine-in' ? $tables[$n % count($tables)] : null,
                'order_type'       => $type,
                'status'           => $status,
                'total_amount'     => round($subtotal + $delivery, 2),
                'customer_name'    => $customer->name,
                'customer_phone'   => $type === 'delivery' ? $customer->phone : null,
                'delivery_address' => $type === 'delivery' ? $address : null,
                'delivery_status'  => match (true) {
                    $type !== 'delivery'     => null,
                    $onTheWay                => 'on_the_way',
                    $live                    => 'unassigned',
                    $status === 'cancelled'  => 'failed',
                    default                  => 'delivered',
                },
                'rider_id' => $type === 'delivery' && $status !== 'cancelled' && (! $live || $onTheWay) ? $riders[$n % count($riders)]->id : null,
            ]);
            $this->at($order, $placed);
            $order->items()->createMany($lines);

            if ($onTheWay) {
                $riders[$n % count($riders)]->update(['status' => 'busy']);
            }

            if ($status === 'paid' || ($status === 'pending' && $type === 'delivery')) {
                $paid = $status === 'paid';
                $this->at(new Payment([
                    'order_id' => $order->id,
                    'user_id'  => $order->user_id,
                    'amount'   => $order->total_amount,
                    'method'   => $paid ? ['cash', 'khqr', 'cash', 'card'][$n % 4] : 'cash',
                    'status'   => $paid ? 'paid' : 'pending',
                    'paid_at'  => $paid ? $placed->copy()->addMinutes(25) : null,
                ]), $placed);
            }
        }
    }

    private function guests(array $customers): void
    {
        $tables = Table::pluck('id')->all();
        foreach ([[1, 18, 'pending'], [1, 19, 'confirmed'], [2, 12, 'pending'], [-3, 18, 'completed']] as $i => [$days, $hour, $status]) {
            Reservation::create([
                'user_id' => $customers[$i][0]->id, 'table_id' => $tables[$i + 3], 'guest_count' => $i + 2,
                'reserved_at' => now()->addDays($days)->setTime($hour, 0), 'status' => $status,
            ]);
        }

        $comments = [
            [5, 'Very tasty, just like home.'], [4, 'Good portion and a fair price.'],
            [5, 'Arrived hot. Will order again!'], [4, 'Fresh and not too sweet.'],
        ];
        foreach (Product::where('is_featured', true)->orderBy('id')->get() as $i => $product) {
            foreach ([0, 1] as $n) {
                [$rating, $comment] = $comments[($i + $n) % count($comments)];
                Review::create([
                    'user_id' => $customers[1 + ($i + $n) % (count($customers) - 1)][0]->id, 'product_id' => $product->id,
                    'rating' => $rating, 'comment' => $comment, 'status' => 'approved',
                ]);
            }
        }

        Contact::create(['name' => 'Sok Dara', 'email' => 'sok.dara@example.com', 'subject' => 'Group booking', 'message' => 'Can you take a group of 20 people next Saturday evening?', 'status' => 'unread']);
        Contact::create(['name' => 'Lim Bopha', 'email' => 'lim.bopha@example.com', 'subject' => 'Opening hours', 'message' => 'Are you open during the Water Festival?', 'status' => 'read']);
    }

    /** Save with a date in the past. */
    private function at(Order|Payment $model, Carbon $date): void
    {
        $model->timestamps = false;
        $model->forceFill(['created_at' => $date, 'updated_at' => $date])->save();
        $model->timestamps = true;
    }
}
