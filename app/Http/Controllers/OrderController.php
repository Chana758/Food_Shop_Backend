<?php

namespace App\Http\Controllers;

use App\Events\OrderPaid;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Rider;
use App\Services\BakongService;
use App\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    // Valid order statuses
    private const VALID_STATUSES = [
        'pending', 'cooking', 'served', 'paid', 'refunded', 'cancelled',
    ];

    // Statuses admin can set directly
    private const ADMIN_UPDATABLE_STATUSES = [
        'pending', 'cooking', 'served', 'cancelled',
    ];

    private const VALID_ORDER_TYPES = [
        'dine-in', 'takeaway', 'delivery',
    ];

    private const VALID_DELIVERY_STATUSES = [
        'unassigned', 'assigned', 'picked_up', 'on_the_way', 'delivered', 'failed',
    ];

    // Stock already settled, do not restore
    private const STOCK_ALREADY_SETTLED_STATUSES = [
        'paid', 'refunded', 'cancelled',
    ];

    private const FINANCIALLY_SETTLED_STATUSES = [
        'paid', 'refunded',
    ];

    private const STOCK_SHORTAGE_NOTE_PREFIX = '⚠️ STOCK SHORTAGE — verify fulfillment: ';

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly BakongService $bakong
    ) {}

    // Delivery fee from config/pricing.php
    private function deliveryFee(): float
    {
        return (float) config('pricing.delivery_fee', 1.00);
    }

    // Free delivery threshold from config/pricing.php
    private function freeDeliveryThreshold(): float
    {
        return (float) config('pricing.free_delivery_threshold', 20.00);
    }

    private function broadcastStatus(Order $order, string $newStatus): void
    {
        $this->broadcastSafely(fn () => new OrderStatusChanged($order->fresh(), $newStatus));
    }

    // Unit price with valid discount applied
    private function effectiveUnitPrice(Product $product): float
    {
        $price    = (float) $product->price;
        $discount = $product->discount_price;

        $hasValidDiscount = $discount !== null
            && (float) $discount > 0
            && (float) $discount < $price
            && (! $product->discount_expires_at || \Carbon\Carbon::parse($product->discount_expires_at)->isFuture());

        return $hasValidDiscount ? (float) $discount : $price;
    }

    // Reject pending payments of an order
    private function voidPendingPayments(Order $order): void
    {
        Payment::where('order_id', $order->id)
            ->where('status', 'pending')
            ->update(['status' => 'rejected']);
    }

    // Everything that goes with cancelling: stock back, pending payments rejected, rider free again
    private function cancelOrder(Order $order): void
    {
        $this->inventory->restoreStock($order);
        $this->voidPendingPayments($order);
        $this->releaseRider($order);
        $order->update(['status' => 'cancelled']);
    }

    private function releaseRider(Order $order): void
    {
        if ($order->rider_id && ! in_array($order->delivery_status, ['delivered', 'failed'], true)) {
            Rider::where('id', $order->rider_id)->where('status', 'busy')->update(['status' => 'available']);
        }
    }

    // Admin endpoints

    // Admin: list orders with filters, newest first.
    public function index(Request $request)
    {
        try {
            $orders = Order::with('items.product', 'table', 'user', 'rider')
                ->when($request->status,          fn($q) => $q->where('status',          $request->status))
                ->when($request->order_type,      fn($q) => $q->where('order_type',      $request->order_type))
                ->when($request->delivery_status, fn($q) => $q->where('delivery_status', $request->delivery_status))
                ->when($request->rider_id,        fn($q) => $q->where('rider_id',        $request->rider_id))
                ->when($request->user_id,         fn($q) => $q->where('user_id',         $request->user_id))
                ->when($request->date_from,       fn($q) => $q->whereDate('created_at', '>=', $request->date_from))
                ->when($request->date_to,         fn($q) => $q->whereDate('created_at', '<=', $request->date_to))
                ->latest()
                ->paginate($this->perPage($request, 15));

            return response()->json([
                'status' => 'success',
                'data'   => $orders,
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Show one order (owner, admin or staff).
    public function show(Order $order)
    {
        $user = auth()->user();

        if (! in_array($user->role, ['admin', 'staff'], true) && $order->user_id !== $user->id) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized',
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data'   => $order->load('items.product', 'table', 'user', 'rider'),
        ], 200);
    }

    // Admin / staff: update status, table or notes (cancel restores stock).
    public function update(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status'   => 'sometimes|in:' . implode(',', self::ADMIN_UPDATABLE_STATUSES),
            'table_id' => 'nullable|exists:tables,id',
            'notes'    => 'nullable|string',
        ]);

        try {
            DB::transaction(function () use ($order, $validated) {
                $order  = Order::lockForUpdate()->findOrFail($order->id);
                $status = $validated['status'] ?? $order->status;

                // Paid, refunded and cancelled are final: money and stock are already settled
                if ($status !== $order->status && in_array($order->status, self::STOCK_ALREADY_SETTLED_STATUSES, true)) {
                    abort(422, "This order is already {$order->status}, its status can't be changed.");
                }

                if ($status === 'cancelled' && $order->status !== 'cancelled') {
                    $this->cancelOrder($order);
                }
                $order->update($validated);
            });

            if (isset($validated['status'])) {
                $this->broadcastStatus($order, $validated['status']);
            }

            return response()->json([
                'status'  => 'success',
                'message' => 'Order updated successfully.',
                'data'    => $order->fresh(['items.product', 'table', 'user', 'rider']),
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: delete an order (blocked once paid/refunded, use refund).
    public function destroy(Order $order)
    {
        if (in_array($order->status, self::FINANCIALLY_SETTLED_STATUSES)) {
            return response()->json([
                'status'  => 'error',
                'message' => "Cannot delete a {$order->status} order — it has an associated payment record. Use refund instead.",
            ], 422);
        }

        try {
            DB::transaction(function () use ($order) {
                if (! in_array($order->status, self::STOCK_ALREADY_SETTLED_STATUSES)) {
                    $this->inventory->restoreStock($order);
                    $this->releaseRider($order);
                }
                $order->delete();
            });

            return response()->json([
                'status'  => 'success',
                'message' => 'Order deleted successfully.',
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: assign a rider to a delivery order (rider must not be busy).
    public function assignRider(Request $request, Order $order)
    {
        $validated = $request->validate([
            'rider_id' => 'required|exists:riders,id',
        ]);

        if ($order->order_type !== 'delivery') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Only delivery orders can be assigned a rider.',
            ], 422);
        }

        if (in_array($order->status, ['cancelled', 'refunded'], true)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Cannot assign rider — this order is ' . $order->status . '.',
            ], 422);
        }

        if (in_array($order->delivery_status, ['delivered', 'failed'])) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Cannot assign rider — delivery already ' . $order->delivery_status . '.',
            ], 422);
        }

        $rider = Rider::find($validated['rider_id']);

        // Same rider can be re-assigned; a different busy rider is blocked
        if (
            $rider
            && $rider->status === 'busy'
            && $order->rider_id !== $rider->id
        ) {
            return response()->json([
                'status'  => 'error',
                'message' => "{$rider->name} is currently busy on another delivery.",
            ], 422);
        }

        try {
            DB::transaction(function () use ($order, $validated) {
                if ($order->rider_id && (int) $order->rider_id !== (int) $validated['rider_id']) {
                    Rider::where('id', $order->rider_id)->update(['status' => 'available']);
                }

                $order->update([
                    'rider_id'        => $validated['rider_id'],
                    'delivery_status' => 'assigned',
                ]);

                Rider::where('id', $validated['rider_id'])->update(['status' => 'busy']);
            });

            $this->broadcastStatus($order, 'assigned');

            return response()->json([
                'status'  => 'success',
                'message' => 'Rider assigned successfully.',
                'data'    => $order->fresh('rider'),
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: update delivery status (photo required for delivered).
    public function updateDeliveryStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'delivery_status' => 'required|in:' . implode(',', self::VALID_DELIVERY_STATUSES),
            'delivery_proof'  => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
        ]);

        if ($order->order_type !== 'delivery') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Only delivery orders have a delivery status.',
            ], 422);
        }

        if (
            $validated['delivery_status'] === 'delivered'
            && ! $order->delivery_proof
            && ! $request->hasFile('delivery_proof')
        ) {
            return response()->json([
                'status'  => 'error',
                'message' => 'A delivery photo is required before marking as delivered.',
            ], 422);
        }

        try {
            $proofPath = null;

            DB::transaction(function () use ($order, $validated, $request, &$proofPath) {
                if ($request->hasFile('delivery_proof')) {
                    $proofPath = $request->file('delivery_proof')->store('deliveries/proofs', 'public');
                    $order->delivery_proof = $proofPath;
                }

                $order->delivery_status = $validated['delivery_status'];
                $order->save();

                if (
                    in_array($validated['delivery_status'], ['delivered', 'failed']) &&
                    $order->rider_id
                ) {
                    Rider::where('id', $order->rider_id)->update(['status' => 'available']);
                }
            });

            $this->broadcastStatus($order, $validated['delivery_status']);

            return response()->json([
                'status'  => 'success',
                'message' => 'Delivery status updated.',
                'data'    => $order->fresh('rider'),
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Customer endpoints

    // Create an order and deduct stock (total includes tax to match the KHQR amount).
    public function store(Request $request)
    {
        $validated = $request->validate([
            'table_id'           => 'nullable|exists:tables,id',
            'order_type'         => 'required|in:' . implode(',', self::VALID_ORDER_TYPES),
            'notes'              => 'nullable|string',
            'customer_name'      => 'required_if:order_type,delivery|nullable|string|max:255',
            'customer_phone'     => 'required_if:order_type,delivery|nullable|string|max:20',
            'delivery_address'   => 'required_if:order_type,delivery|nullable|string',
            'discount_amount'    => 'nullable|numeric|min:0',
            'tax_amount'         => 'nullable|numeric|min:0',
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity'   => 'required|integer|min:1',
            'items.*.note'       => 'nullable|string',
        ]);

        if ($validated['order_type'] === 'dine-in' && empty($validated['table_id'])) {
            return response()->json([
                'status'  => 'error',
                'message' => 'table_id is required for dine-in orders.',
            ], 422);
        }

        try {
            $order = DB::transaction(function () use ($validated) {
                $totalAmount = 0;
                $itemsData   = [];

                foreach ($validated['items'] as $item) {
                    $product = Product::lockForUpdate()->find($item['product_id']);

                    // Deleted or switched off since the customer opened the menu
                    if (! $product || ! $product->is_active) {
                        abort(422, 'A product in this order is no longer available.');
                    }

                    if ($product->stock_quantity < $item['quantity']) {
                        abort(422, "Insufficient stock for: {$product->name}.");
                    }

                    $price        = $this->effectiveUnitPrice($product);
                    $lineSubtotal = $price * $item['quantity'];
                    $totalAmount += $lineSubtotal;

                    $itemsData[] = [
                        'product_id' => $product->id,
                        'price'      => $price,
                        'quantity'   => $item['quantity'],
                        'subtotal'   => $lineSubtotal,
                        'note'       => $item['note'] ?? null,
                    ];

                    $product->decrement('stock_quantity', $item['quantity']);
                }

                // Only staff (POS) may give a discount or set tax. A customer's
                // request must not be able to send its own discount_amount.
                $isStaff = in_array(strtolower((string) (auth()->user()->role ?? '')), ['admin', 'staff'], true);

                $discountAmount = $isStaff
                    ? min(max((float) ($validated['discount_amount'] ?? 0), 0), $totalAmount)
                    : 0;

                // Tax applied after discount
                $taxAmount = $isStaff ? max((float) ($validated['tax_amount'] ?? 0), 0) : 0;

                $deliveryFee = ($validated['order_type'] === 'delivery'
                    && $totalAmount > 0
                    && $totalAmount < $this->freeDeliveryThreshold())
                    ? $this->deliveryFee()
                    : 0;

                $finalTotal = round($totalAmount - $discountAmount + $deliveryFee + $taxAmount, 2);

                $order = Order::create([
                    'user_id'          => auth()->id(),
                    'table_id'         => $validated['table_id'] ?? null,
                    'order_type'       => $validated['order_type'],
                    'status'           => 'pending',
                    'total_amount'     => $finalTotal,
                    'discount_amount'  => $discountAmount,
                    'tax_amount'       => $taxAmount,
                    'notes'            => $validated['notes'] ?? null,
                    'customer_name'    => $validated['customer_name']    ?? null,
                    'customer_phone'   => $validated['customer_phone']   ?? null,
                    'delivery_address' => $validated['delivery_address'] ?? null,
                    'delivery_status'  => $validated['order_type'] === 'delivery' ? 'unassigned' : null,
                ]);

                foreach ($itemsData as $data) {
                    $order->items()->create($data);
                }

                return $order;
            });

            $this->broadcastStatus($order, 'created');

            return response()->json([
                'status' => 'success',
                'data'   => $order->load('items.product', 'table', 'user', 'rider'),
            ], 201);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Create a paid order once Bakong confirms the KHQR payment. The checkout page calls it every
     * few seconds with the MD5 of its QR; until the money arrives the answer is { paid: false }.
     */
    public function storeIfKhqrPaid(Request $request)
    {
        $validated = $request->validate([
            'order_type'         => 'required|in:' . implode(',', self::VALID_ORDER_TYPES),
            'notes'              => 'nullable|string',
            'customer_name'      => 'required_if:order_type,delivery|nullable|string|max:255',
            'customer_phone'     => 'required_if:order_type,delivery|nullable|string|max:20',
            'delivery_address'   => 'required_if:order_type,delivery|nullable|string',
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity'   => 'required|integer|min:1',
            'transaction_ref'    => 'required|string|max:64',
        ]);

        $ref  = $validated['transaction_ref'];
        // Two polls at the same moment must not create two orders
        $lock = Cache::lock("khqr:{$ref}", 30);

        if (! $lock->get()) {
            return response()->json(['status' => 'success', 'paid' => false], 200); // the next poll gets the order
        }

        try {
            if ($existing = Payment::where('transaction_ref', $ref)->first()) {
                abort_if($existing->user_id !== auth()->id(), 403, 'This payment belongs to another order.');

                return $existing->status === 'paid'
                    ? $this->khqrPaid($existing->order, 200)
                    : response()->json(['status' => 'success', 'paid' => false], 200);
            }

            // The server works out the price itself
            $products = Product::withTrashed()->findMany(array_column($validated['items'], 'product_id'))->keyBy('id');
            $subtotal = 0;
            foreach ($validated['items'] as $item) {
                $subtotal += $this->effectiveUnitPrice($products[$item['product_id']]) * $item['quantity'];
            }

            $deliveryFee = $validated['order_type'] === 'delivery' && $subtotal > 0 && $subtotal < $this->freeDeliveryThreshold()
                ? $this->deliveryFee()
                : 0;
            $total = round($subtotal + $deliveryFee, 2);

            if (! $this->bakong->matches($this->bakong->findPayment($ref), $total)) {
                return response()->json(['status' => 'success', 'paid' => false], 200);
            }

            // The money arrived: the order is always saved, even when stock ran out meanwhile
            $order = $this->savePaidKhqrOrder($validated, $total, $ref);
            $this->broadcastSafely(fn () => new OrderPaid($order->fresh()));

            return $this->khqrPaid($order, 201);
        } catch (\Throwable $th) {
            return $this->fail($th);
        } finally {
            $lock->release();
        }
    }

    private function khqrPaid(Order $order, int $status)
    {
        return response()->json([
            'status' => 'success',
            'paid'   => true,
            'data'   => $order->load('items.product', 'table', 'user', 'rider'),
        ], $status);
    }

    private function savePaidKhqrOrder(array $validated, float $total, string $ref): Order
    {
        return DB::transaction(function () use ($validated, $total, $ref) {
            $order = Order::create([
                'user_id'          => auth()->id(),
                'order_type'       => $validated['order_type'],
                'status'           => 'paid',
                'total_amount'     => $total,
                'discount_amount'  => 0,
                'notes'            => $validated['notes'] ?? null,
                'customer_name'    => $validated['customer_name']    ?? null,
                'customer_phone'   => $validated['customer_phone']   ?? null,
                'delivery_address' => $validated['delivery_address'] ?? null,
                'delivery_status'  => $validated['order_type'] === 'delivery' ? 'unassigned' : null,
            ]);

            Payment::create([
                'order_id'        => $order->id,
                'user_id'         => auth()->id(),
                'amount'          => $total,
                'method'          => 'khqr',
                'status'          => 'paid',
                'transaction_ref' => $ref,
                'paid_at'         => now(),
            ]);

            $shortages = [];
            foreach ($validated['items'] as $item) {
                $product = Product::withTrashed()->lockForUpdate()->findOrFail($item['product_id']);
                $price   = $this->effectiveUnitPrice($product);
                $stock   = max(0, (int) $product->stock_quantity);

                if ($stock < $item['quantity']) {
                    $shortages[] = "{$product->name} (need {$item['quantity']}, had {$stock})";
                }

                $order->items()->create([
                    'product_id' => $product->id,
                    'price'      => $price,
                    'quantity'   => $item['quantity'],
                    'subtotal'   => round($price * $item['quantity'], 2),
                ]);
                $product->update(['stock_quantity' => max(0, $stock - $item['quantity'])]);
            }

            if ($shortages) {
                $order->update([
                    'notes' => self::STOCK_SHORTAGE_NOTE_PREFIX . implode('; ', $shortages)
                        . ($order->notes ? " | {$order->notes}" : ''),
                ]);
                Log::critical('KHQR order paid but stock was short', ['order_id' => $order->id, 'shortages' => $shortages]);
            }

            return $order;
        });
    }

    // List my orders, newest first.
    public function myOrders(Request $request)
    {
        try {
            $orders = Order::with('items.product', 'table', 'rider')
                ->where('user_id', auth()->id())
                ->when($request->status,     fn($q) => $q->where('status',     $request->status))
                ->when($request->order_type, fn($q) => $q->where('order_type', $request->order_type))
                ->latest()
                ->paginate($this->perPage($request, 10));

            return response()->json([
                'status' => 'success',
                'data'   => $orders,
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Cancel my pending order and restore stock.
    public function cancel(Order $order)
    {
        if ($order->user_id !== auth()->id()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized',
            ], 403);
        }

        try {
            DB::transaction(function () use ($order) {
                // Locked, so a double click can't put the stock back twice
                $order = Order::lockForUpdate()->findOrFail($order->id);
                abort_if($order->status !== 'pending', 422, 'Only pending orders can be cancelled. Current status: ' . $order->status);

                $this->cancelOrder($order);
            });

            $this->broadcastStatus($order, 'cancelled');

            return response()->json([
                'status'  => 'success',
                'message' => 'Order cancelled.',
                'data'    => $order->fresh('items.product'),
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: order stats by status, type, today, month and top products.
    public function stats()
    {
        try {
            $today = \Carbon\Carbon::today('Asia/Phnom_Penh');

            $stats = [
                'by_status' => Order::selectRaw('status, COUNT(*) as count')
                    ->groupBy('status')->get(),

                'by_type' => Order::selectRaw('order_type, COUNT(*) as count, SUM(total_amount) as revenue')
                    ->groupBy('order_type')->get(),

                'by_delivery_status' => Order::where('order_type', 'delivery')
                    ->selectRaw('delivery_status, COUNT(*) as count')
                    ->groupBy('delivery_status')->get(),

                'today' => [
                    'orders'  => Order::whereDate('created_at', $today)->count(),
                    'revenue' => Order::whereDate('created_at', $today)
                        ->where('status', 'paid')->sum('total_amount'),
                ],

                'this_month' => [
                    'orders'  => Order::whereMonth('created_at', now()->month)
                        ->whereYear('created_at', now()->year)->count(),
                    'revenue' => Order::whereMonth('created_at', now()->month)
                        ->whereYear('created_at', now()->year)
                        ->where('status', 'paid')->sum('total_amount'),
                ],

                'top_products' => DB::table('order_items')
                    ->join('products', 'order_items.product_id', '=', 'products.id')
                    ->join('orders',   'order_items.order_id',   '=', 'orders.id')
                    ->where('orders.status', 'paid')
                    ->selectRaw('products.id, products.name, SUM(order_items.quantity) as total_sold, SUM(order_items.subtotal) as revenue')
                    ->groupBy('products.id', 'products.name')
                    ->orderByDesc('total_sold')
                    ->limit(10)
                    ->get(),
            ];

            return response()->json([
                'status' => 'success',
                'data'   => $stats,
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }
}