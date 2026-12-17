<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Legacy Stripe Checkout, kept as a rollback path (PAYMENT_PROVIDER=stripe)
 * and to verify historical sessions. Same API calls the old controller made.
 */
class StripeGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'stripe';
    }

    private function secret(): string
    {
        return (string) config('services.stripe.secret');
    }

    public function isConfigured(): bool
    {
        $s = $this->secret();

        return $s !== '' && !str_starts_with($s, 'sk_test_YOUR') && $s !== 'sk_test_placeholder_key';
    }

    public function isLive(): bool
    {
        return str_starts_with($this->secret(), 'sk_live_');
    }

    public function createCheckout(Order $order, array $lines, array $urls): CheckoutSession
    {
        if (!$this->isConfigured()) {
            throw new PaymentException('Stripe is not configured on the server');
        }

        $params = [
            'mode' => 'payment',
            'success_url' => $urls['success'],
            'cancel_url' => $urls['cancelled'],
            'client_reference_id' => $order->order_number,
            'metadata' => ['order_id' => $order->id, 'order_number' => $order->order_number],
        ];
        $currency = strtolower(config('payments.currency', 'AED'));
        if ((float) $order->discount_amount > 0) {
            // Stripe line items cannot be negative: charge the discounted total as one line.
            $lines = [['name' => 'NUMBER EIGHT ' . $order->order_number, 'quantity' => 1, 'unit_amount' => (float) $order->grand_total]];
        }
        foreach ($lines as $i => $line) {
            $params["line_items[{$i}][price_data][currency]"] = $currency;
            $params["line_items[{$i}][price_data][product_data][name]"] = $line['name'];
            $params["line_items[{$i}][price_data][unit_amount]"] = (int) round($line['unit_amount'] * 100);
            $params["line_items[{$i}][quantity]"] = $line['quantity'];
        }

        try {
            $res = Http::asForm()->withToken($this->secret())->timeout(15)
                ->post('https://api.stripe.com/v1/checkout/sessions', $params);
        } catch (ConnectionException $e) {
            throw new PaymentException('Payment gateway timed out', 0, $e);
        }

        if (!$res->successful() || empty($res['id'])) {
            throw new PaymentException('Payment gateway rejected the checkout request');
        }

        return new CheckoutSession($res['id'], $res['url']);
    }

    public function retrieveCheckout(string $checkoutId): CheckoutStatus
    {
        try {
            $res = Http::withToken($this->secret())->timeout(15)
                ->get('https://api.stripe.com/v1/checkout/sessions/' . rawurlencode($checkoutId));
        } catch (ConnectionException $e) {
            throw new PaymentException('Payment gateway timed out', 0, $e);
        }
        if (!$res->successful()) {
            throw new PaymentException('Could not retrieve checkout from payment gateway');
        }

        $status = match (true) {
            ($res['payment_status'] ?? '') === 'paid' => CheckoutStatus::PAID,
            ($res['status'] ?? '') === 'expired' => CheckoutStatus::EXPIRED,
            default => CheckoutStatus::PENDING,
        };

        return new CheckoutStatus(
            status: $status,
            amount: isset($res['amount_total']) ? $res['amount_total'] / 100 : null,
            currency: isset($res['currency']) ? strtoupper($res['currency']) : null,
            chargeId: $res['payment_intent'] ?? null,
            paymentMethod: 'card',
            referenceId: $res['client_reference_id'] ?? null,
        );
    }
}
