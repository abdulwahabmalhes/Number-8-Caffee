<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Simulated hosted checkout for development, staging and automated tests.
 * No money moves. Refused when APP_ENV=production.
 */
class MockGateway implements PaymentGateway
{
    private const TTL = 3600;

    public function name(): string
    {
        return 'mock';
    }

    public function isConfigured(): bool
    {
        return (bool) config('payments.mock.allowed');
    }

    public function isLive(): bool
    {
        return false;
    }

    public function createCheckout(Order $order, array $lines, array $urls): CheckoutSession
    {
        $this->guard();

        $id = 'mock_' . Str::uuid();
        Cache::put($this->key($id), [
            'status' => 'created',
            'amount' => round((float) $order->grand_total, 2),
            'currency' => strtoupper(config('payments.currency', 'AED')),
            'reference_id' => 'N8-' . $order->id,
            'urls' => $urls,
        ], self::TTL);

        return new CheckoutSession($id, url('/api/v1/payments/mock/' . $id));
    }

    public function retrieveCheckout(string $checkoutId): CheckoutStatus
    {
        $this->guard();

        $data = Cache::get($this->key($checkoutId));
        if (!$data) {
            return new CheckoutStatus(CheckoutStatus::EXPIRED, null, null);
        }

        $map = ['created' => CheckoutStatus::PENDING, 'paid' => CheckoutStatus::PAID,
            'cancelled' => CheckoutStatus::CANCELLED, 'expired' => CheckoutStatus::EXPIRED,
            'failed' => CheckoutStatus::FAILED];

        return new CheckoutStatus(
            status: $map[$data['status']] ?? CheckoutStatus::PENDING,
            amount: $data['amount'],
            currency: $data['currency'],
            chargeId: $data['status'] === 'paid' ? 'mock_charge_' . substr($checkoutId, 5, 8) : null,
            paymentMethod: $data['status'] === 'paid' ? 'card' : null,
            referenceId: $data['reference_id'],
        );
    }

    /** Used by the mock hosted page and by tests to simulate the customer's action. */
    public function simulate(string $checkoutId, string $status, ?array $override = null): ?array
    {
        $this->guard();

        $data = Cache::get($this->key($checkoutId));
        if (!$data) {
            return null;
        }
        $data['status'] = $status;
        if ($override) {
            $data = array_merge($data, $override);
        }
        Cache::put($this->key($checkoutId), $data, self::TTL);

        return $data;
    }

    public function peek(string $checkoutId): ?array
    {
        return Cache::get($this->key($checkoutId));
    }

    private function key(string $id): string
    {
        return 'mock_checkout:' . $id;
    }

    private function guard(): void
    {
        if (!$this->isConfigured()) {
            throw new PaymentException('Mock payment provider is disabled in production');
        }
    }
}
