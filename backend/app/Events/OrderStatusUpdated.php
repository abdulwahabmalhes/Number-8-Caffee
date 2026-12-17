<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use App\Models\Order;

class OrderStatusUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $order;

    /**
     * Create a new event instance.
     */
    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel('orders'),
        ];
    }
    /**
     * Public channel: send only what the barista/status screens need, never customer data.
     */
    public function broadcastWith(): array
    {
        return [
            "order" => [
                "id" => $this->order->id,
                "order_number" => $this->order->order_number,
                "status" => $this->order->status,
                "order_type" => $this->order->order_type,
                "payment_status" => $this->order->payment_status,
            ],
        ];
    }
}
