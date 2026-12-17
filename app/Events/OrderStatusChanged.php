<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;


class OrderStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Order $order,
        public string $newStatus
    ) {}

    public function broadcastOn(): array
    {
        return [
            new Channel('orders'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.status.changed';
    }

    // The channel is public, so no customer name, phone or address. The pages reload the data themselves.
    public function broadcastWith(): array
    {
        return [
            'order' => [
                'id'              => $this->order->id,
                'status'          => $this->order->status,
                'delivery_status' => $this->order->delivery_status,
                'order_type'      => $this->order->order_type,
                'new_status'      => $this->newStatus,
                'updated_at'      => $this->order->updated_at?->toISOString(),
            ],
        ];
    }
}
