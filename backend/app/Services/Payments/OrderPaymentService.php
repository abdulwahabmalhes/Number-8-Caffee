<?php

namespace App\Services\Payments;

use App\Events\OrderCreated;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single place where an online order becomes "paid".
 * Used by the return page, the app's verify call, the webhook and the
 * reconciliation command, so every path applies the same checks.
 */
class OrderPaymentService
{
    public function __construct(private PaymentManager $payments) {}

    /**
     * Ask the provider for the real state of the order's checkout and apply it.
     * Safe to call any number of times, concurrently: an order is confirmed once.
     */
    public function reconcile(Order $order): Order
    {
        if ($order->payment_status === 'paid' || empty($order->payment_reference)) {
            return $order;
        }

        $gateway = $this->payments->driver($order->payment_provider);
        $remote = $gateway->retrieveCheckout($order->payment_reference);

        return $this->apply($order, $remote);
    }

    public function apply(Order $order, CheckoutStatus $remote): Order
    {
        $confirmed = false;

        $order = DB::transaction(function () use ($order, $remote, &$confirmed) {
            /** @var Order $locked */
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if ($locked->payment_status === 'paid') {
                return $locked; // already confirmed by another path (webhook/return/verify)
            }

            if ($remote->isPaid()) {
                $expected = round((float) $locked->grand_total, 2);
                $currency = strtoupper(config('payments.currency', 'AED'));

                if ($remote->amount === null || abs(round($remote->amount, 2) - $expected) > 0.009
                    || ($remote->currency !== null && $remote->currency !== $currency)) {
                    Log::critical('Payment amount/currency mismatch, order NOT confirmed', [
                        'order_id' => $locked->id,
                        'expected' => $expected,
                        'received' => $remote->amount,
                        'currency' => $remote->currency,
                    ]);
                    $locked->update(['payment_error' => 'amount_mismatch']);

                    return $locked;
                }

                $locked->update([
                    'payment_status' => 'paid',
                    'status' => $locked->status === 'payment_pending' ? 'new' : $locked->status,
                    'paid_at' => now(),
                    'payment_charge_id' => $remote->chargeId,
                    'payment_currency' => $remote->currency ?? $currency,
                    'payment_error' => null,
                ]);
                $confirmed = true;

                return $locked;
            }

            if (in_array($remote->status, [CheckoutStatus::CANCELLED, CheckoutStatus::EXPIRED, CheckoutStatus::FAILED], true)) {
                // Order stays hidden from the barista (status payment_pending); customer can retry.
                $locked->update(['payment_status' => $remote->status]);
            }

            return $locked;
        });

        if ($confirmed) {
            // Same event the Stripe flow fired: dashboard, barista screen, notifications.
            try {
                event(new OrderCreated($order));
            } catch (\Throwable $e) {
                Log::warning('OrderCreated broadcast failed: ' . $e->getMessage());
            }
        }

        return $order;
    }
}
