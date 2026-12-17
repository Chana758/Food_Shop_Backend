<?php

namespace App\Http\Controllers;

use App\Events\OrderPaid;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\Payment;
use App\Services\BakongService;
use App\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PaymentController extends Controller
{
    public function __construct(
        private readonly BakongService $bakong,
        private readonly InventoryService $inventory
    ) {}

    /** Marks the payment and its order paid, once. False when it was not pending any more. */
    private function markPaid(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment) {
            $locked = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($locked->status !== 'pending') {
                return false;
            }

            $locked->update(['status' => 'paid', 'paid_at' => now()]);
            $locked->order->update(['status' => 'paid']);
            $this->broadcastSafely(fn () => new OrderPaid($locked->order->fresh()));

            return true;
        });
    }

    // Admin endpoints

    // Admin: list payments with filters, newest first.
    public function index(Request $request)
    {
        try {
            $payments = Payment::with(['order.items.product', 'user'])
                ->when($request->status,  fn($q) => $q->where('status',  $request->status))
                ->when($request->method,  fn($q) => $q->where('method',  $request->method))
                ->when($request->user_id, fn($q) => $q->where('user_id', $request->user_id))
                ->when($request->date_from, fn($q) => $q->whereDate('created_at', '>=', $request->date_from))
                ->when($request->date_to,   fn($q) => $q->whereDate('created_at', '<=', $request->date_to))
                ->latest()
                ->paginate($this->perPage($request, 15));

            return response()->json(['status' => 'success', 'data' => $payments], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: show one payment with its order.
    public function show(Payment $payment)
    {
        return response()->json([
            'status' => 'success',
            'data'   => $payment->load('order.items.product', 'user'),
        ], 200);
    }

    // Admin: confirm a pending payment and mark the order paid (safe against double confirm).
    public function confirm(Payment $payment)
    {
        if ($payment->status !== 'pending') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Only pending payments can be confirmed. Current status: ' . $payment->status,
            ], 422);
        }

        try {
            $this->markPaid($payment);

            return response()->json([
                'status'  => 'success',
                'message' => 'Payment confirmed successfully.',
                'data'    => $payment->fresh(['order', 'user']),
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: reject a pending payment and cancel the order.
    public function reject(Payment $payment)
    {
        if ($payment->status !== 'pending') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Only pending payments can be rejected. Current status: ' . $payment->status,
            ], 422);
        }

        try {
            DB::transaction(function () use ($payment) {
                $payment->update(['status' => 'rejected']);

                $order = Order::lockForUpdate()->findOrFail($payment->order_id);
                if (! in_array($order->status, ['paid', 'refunded', 'cancelled'], true)) {
                    $this->inventory->restoreStock($order);
                    $order->update(['status' => 'cancelled']);
                }
            });

            $this->broadcastSafely(fn () => new OrderStatusChanged($payment->order->fresh(), 'cancelled'));

            return response()->json([
                'status'  => 'success',
                'message' => 'Payment rejected.',
                'data'    => $payment->fresh(['order', 'user']),
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: refund a paid payment and mark the order refunded.
    public function refund(Payment $payment)
    {
        if ($payment->status !== 'paid') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Only paid payments can be refunded. Current status: ' . $payment->status,
            ], 422);
        }

        try {
            DB::transaction(function () use ($payment) {
                $payment->update(['status' => 'refunded']);
                $payment->order->update(['status' => 'refunded']);
            });

            $this->broadcastSafely(fn () => new OrderStatusChanged($payment->order->fresh(), 'refunded'));

            return response()->json([
                'status'  => 'success',
                'message' => 'Payment refunded successfully.',
                'data'    => $payment->fresh(['order', 'user']),
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Admin: delete an unpaid payment and its receipt image.
    public function destroy(Payment $payment)
    {
        if ($payment->status === 'paid') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Cannot delete a paid payment. Use refund instead.',
            ], 422);
        }

        try {
            if ($payment->receipt_image) {
                Storage::disk('public')->delete($payment->receipt_image);
            }
            $payment->delete();

            return response()->json(['status' => 'success', 'message' => 'Payment deleted successfully.'], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Customer / staff endpoints

    // Create a payment for an order (staff may use paid_now for cash/card; KHQR always via Bakong).
    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_id'        => 'required|exists:orders,id',
            'method'          => 'required|in:cash,khqr,card',
            'transaction_ref' => 'nullable|string|unique:payments,transaction_ref',
            'receipt_image'   => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
            'paid_now'        => 'sometimes|boolean',
        ]);

        $receiptPath = null;

        try {
            $order = Order::findOrFail($validated['order_id']);

            // Ownership guard
            $user = auth()->user();
            if ($order->user_id !== $user->id && ! in_array($user->role, ['admin', 'staff'])) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Unauthorized',
                ], 403);
            }

            // A cancelled order already gave its stock back
            if (in_array($order->status, ['cancelled', 'refunded'], true)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => "This order is {$order->status}, it can't be paid.",
                ], 422);
            }

            $alreadyPaid = Payment::where('order_id', $order->id)
                ->where('status', 'paid')
                ->exists();

            if ($alreadyPaid) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'This order has already been paid.',
                ], 422);
            }

            // Void stale pending payments (outside the transaction on purpose)
            Payment::where('order_id', $order->id)
                ->where('status', 'pending')
                ->update(['status' => 'rejected']);

            // Only staff/admin, cash/card only; KHQR must go through Bakong
            $markPaidNow = in_array($user->role, ['admin', 'staff'])
                && ($validated['paid_now'] ?? false)
                && in_array($validated['method'], ['cash', 'card']);

            $payment = DB::transaction(function () use ($request, $validated, $order, &$receiptPath, $markPaidNow) {
                if ($request->hasFile('receipt_image')) {
                    $receiptPath = $request->file('receipt_image')->store('payments/receipts', 'public');
                }

                $payment = Payment::create([
                    'order_id'        => $order->id,
                    'user_id'         => auth()->id(),
                    // total_amount already includes discount, tax and delivery fee
                    'amount'          => $order->total_amount,
                    'method'          => $validated['method'],
                    'status'          => $markPaidNow ? 'paid' : 'pending',
                    'transaction_ref' => $validated['transaction_ref'] ?? null,
                    'receipt_image'   => $receiptPath,
                    'paid_at'         => $markPaidNow ? now() : null,
                ]);

                if ($markPaidNow) {
                    $order->update(['status' => 'paid']);
                }

                return $payment;
            });

            if ($markPaidNow) {
                $this->broadcastSafely(fn () => new OrderPaid($payment->order->fresh()));
            }

            return response()->json([
                'status' => 'success',
                'data'   => $payment->load('order', 'user'),
            ], 201);
        } catch (\Throwable $th) {
            // Delete orphaned upload
            if ($receiptPath) {
                Storage::disk('public')->delete($receiptPath);
            }
            return $this->fail($th);
        }
    }

    // Check KHQR status with Bakong (paid only if Bakong data exists and amount matches).
    public function checkStatus(Payment $payment)
    {
        if ($payment->user_id !== auth()->id() && !in_array(auth()->user()->role, ['admin', 'staff'])) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        if ($payment->status === 'paid') {
            return response()->json([
                'status' => 'success',
                'paid'   => true,
                'data'   => $payment->load('order'),
            ]);
        }

        // Rejected (the order was cancelled) or refunded: never paid again by itself
        if ($payment->status !== 'pending' || ! $payment->transaction_ref) {
            return response()->json([
                'status'  => 'success',
                'paid'    => false,
                'message' => 'Nothing to check — an admin can confirm it by hand.',
            ]);
        }

        if ($this->bakong->matches($this->bakong->findPayment($payment->transaction_ref), (float) $payment->amount)) {
            $this->markPaid($payment);
        }

        $payment->refresh();

        return response()->json([
            'status' => 'success',
            'paid'   => $payment->status === 'paid',
            'data'   => $payment->load('order'),
        ]);
    }

    // List my payments, newest first.
    public function myPayments(Request $request)
    {
        try {
            $payments = Payment::with(['order.items.product'])
                ->where('user_id', auth()->id())
                ->when($request->status, fn($q) => $q->where('status', $request->status))
                ->latest()
                ->paginate($this->perPage($request, 10));

            return response()->json(['status' => 'success', 'data' => $payments], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    // Upload a receipt image for my pending payment.
    public function uploadReceipt(Request $request, Payment $payment)
    {
        if ($payment->user_id !== auth()->id()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        if ($payment->status !== 'pending') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Receipt can only be uploaded for pending payments.',
            ], 422);
        }

        $request->validate([
            'receipt_image' => 'required|image|mimes:jpg,jpeg,png|max:5120',
        ]);

        try {
            if ($payment->receipt_image) {
                Storage::disk('public')->delete($payment->receipt_image);
            }

            $path = $request->file('receipt_image')->store('payments/receipts', 'public');
            $payment->update(['receipt_image' => $path]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Receipt uploaded successfully.',
                'data'    => $payment->fresh(),
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }


    // Admin: revenue, refunds and counts by status, method, today and month.
    public function stats()
    {
        try {
            $stats = [
                'total_revenue'  => Payment::where('status', 'paid')->sum('amount'),
                'total_refunded' => Payment::where('status', 'refunded')->sum('amount'),

                'by_status' => Payment::selectRaw('status, COUNT(*) as count, SUM(amount) as total')
                    ->groupBy('status')->get(),

                'by_method' => Payment::selectRaw('method, COUNT(*) as count, SUM(amount) as total')
                    ->where('status', 'paid')->groupBy('method')->get(),

                // Excludes cash: COD stays pending until confirmed
                'pending_confirmation_count' => Payment::where('status', 'pending')
                    ->where('method', '!=', 'cash')
                    ->count(),

                'today' => [
                    'count'   => Payment::whereDate('paid_at', today())->where('status', 'paid')->count(),
                    'revenue' => Payment::whereDate('paid_at', today())->where('status', 'paid')->sum('amount'),
                ],
                'this_month' => [
                    'count'   => Payment::whereMonth('paid_at', now()->month)->whereYear('paid_at', now()->year)
                        ->where('status', 'paid')->count(),
                    'revenue' => Payment::whereMonth('paid_at', now()->month)->whereYear('paid_at', now()->year)
                        ->where('status', 'paid')->sum('amount'),
                ],
            ];

            return response()->json(['status' => 'success', 'data' => $stats], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }
}