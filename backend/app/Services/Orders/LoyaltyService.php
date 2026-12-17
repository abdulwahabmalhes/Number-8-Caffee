<?php

namespace App\Services\Orders;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;

/**
 * Loyalty: buy N cups (Setting loyalty_target_cups, default 8) → next cup free.
 * Cups = item quantities on paid orders (not order count). A redeemed reward is
 * recorded on the order (loyalty_discount > 0), so it cannot be used twice.
 */
class LoyaltyService
{
    public function target(): int
    {
        $t = (int) Setting::get('loyalty_target_cups', 8);

        return $t > 0 ? $t : 8;
    }

    public function status(Customer $customer): array
    {
        $target = $this->target();

        $paidOrderIds = Order::where('customer_id', $customer->id)->where('payment_status', 'paid')->pluck('id');
        $cups = (int) OrderItem::whereIn('order_id', $paidOrderIds)->sum('quantity');

        // Every redeemed free cup is itself not a "bought" cup.
        $redeemed = (int) Order::where('customer_id', $customer->id)
            ->where('loyalty_discount', '>', 0)
            ->where('status', '!=', 'cancelled')
            ->whereNotIn('payment_status', ['failed', 'cancelled', 'expired'])
            // an online checkout that was abandoned >30 min ago gives the reward back
            ->where(fn ($q) => $q->where('status', '!=', 'payment_pending')
                ->orWhere('created_at', '>=', now()->subMinutes(30)))
            ->count();

        $bought = max(0, $cups - $redeemed);
        $earned = intdiv($bought, $target);
        $available = max(0, $earned - $redeemed);

        return [
            'target_cups' => $target,
            'total_cups' => $bought,
            'progress' => $bought % $target,
            'cups_to_next_reward' => $target - ($bought % $target),
            'rewards_earned' => $earned,
            'rewards_redeemed' => $redeemed,
            'rewards_available' => $available,
        ];
    }

    /** Discount for one free cup: the cheapest single unit in the cart. */
    public function rewardDiscount(Customer $customer, array $unitPrices): float
    {
        if (empty($unitPrices) || $this->status($customer)['rewards_available'] < 1) {
            return 0.0;
        }

        return round(min($unitPrices), 2);
    }
}
