<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $guarded = [];

    public const OFFLINE_METHODS = ['cash', 'wallet', 'pay_at_cashier'];

    protected static function booted(): void
    {
        // Counter-collected orders become "paid" when handed over, from any screen
        // (operations hub, Filament, manager). Needed for loyalty and sales reports.
        static::saving(function (Order $order) {
            if ($order->isDirty('status') && $order->status === 'delivered'
                && $order->payment_status === 'pending'
                && in_array($order->payment_method ?? 'cash', self::OFFLINE_METHODS, true)) {
                $order->payment_status = 'paid';
                $order->paid_at = $order->paid_at ?? now();
            }
        });
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function table()
    {
        return $this->belongsTo(Table::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
    /** "#NE####" like before, checked against existing orders to avoid collisions. */
    public static function newNumber(): string
    {
        for ($i = 0; $i < 20; $i++) {
            $n = "#NE" . random_int(1000, 9999);
            if (!static::where("order_number", $n)->exists()) {
                return $n;
            }
        }
        do {
            $n = "#NE" . random_int(10000, 999999);
        } while (static::where("order_number", $n)->exists());

        return $n;
    }
}
