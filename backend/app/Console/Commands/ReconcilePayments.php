<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Payments\OrderPaymentService;
use App\Services\Payments\PaymentException;
use Illuminate\Console\Command;

/**
 * Catches payments whose customer closed the app and whose webhook was missed:
 * re-checks recent pending online orders against the provider.
 */
class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile {--hours=24}';

    protected $description = 'Re-verify pending online payments with the payment provider';

    public function handle(OrderPaymentService $service): int
    {
        $orders = Order::where('payment_status', 'pending')
            ->where('status', 'payment_pending')
            ->whereNotNull('payment_reference')
            ->whereIn('payment_provider', ['nomod', 'mock'])
            ->where('created_at', '>=', now()->subHours((int) $this->option('hours')))
            ->get();

        $paid = 0;
        foreach ($orders as $order) {
            try {
                if ($service->reconcile($order)->payment_status === 'paid') {
                    $paid++;
                }
            } catch (PaymentException $e) {
                $this->warn("Order {$order->id}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$orders->count()} pending orders, confirmed {$paid}.");

        return self::SUCCESS;
    }
}
