<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Nomod Hosted Checkout.
 * Docs: https://nomod.com/docs/api-reference/create-checkout
 *       https://nomod.com/docs/api-reference/retrieve-checkout
 */
class NomodGateway implements PaymentGateway
{
    /** Documented checkout statuses: created, cancelled, expired, paid. */
    private const STATUS_MAP = [
        'created' => CheckoutStatus::PENDING,
        'paid' => CheckoutStatus::PAID,
        'cancelled' => CheckoutStatus::CANCELLED,
        'expired' => CheckoutStatus::EXPIRED,
    ];

    public function name(): string
    {
        return 'nomod';
    }

    public function isConfigured(): bool
    {
        $key = (string) config('payments.nomod.api_key');

        return $key !== '' && !str_contains(strtolower($key), 'placeholder');
    }

    public function isLive(): bool
    {
        // Nomod only documents live keys; there is no separate sandbox.
        return $this->isConfigured();
    }

    public function createCheckout(Order $order, array $lines, array $urls): CheckoutSession
    {
        $currency = strtoupper(config('payments.currency', 'AED'));

        $items = [];
        foreach ($lines as $i => $line) {
            $total = round($line['unit_amount'] * $line['quantity'], 2);
            $items[] = [
                'item_id' => (string) ($i + 1),
                'name' => mb_substr($line['name'], 0, 100),
                'quantity' => (int) $line['quantity'],
                'unit_amount' => $this->money($line['unit_amount']),
                'total_amount' => $this->money($total),
                'net_amount' => $this->money($total),
            ];
        }

        $payload = [
            'reference_id' => $this->referenceFor($order),
            'amount' => $this->money((float) $order->grand_total),
            'currency' => $currency,
            'items' => $items,
            // Documented optional field: total discount; 'amount' is already after discount.
            'discount' => $this->money((float) $order->discount_amount),
            'success_url' => $urls['success'],
            'failure_url' => $urls['failure'],
            'cancelled_url' => $urls['cancelled'],
            'metadata' => [
                'order_id' => (string) $order->id,
                'order_number' => (string) $order->order_number,
            ],
        ];

        $customer = $order->customer;
        if ($customer) {
            $c = array_filter([
                'first_name' => $customer->name ?? null,
                'email' => $customer->email ?? null,
                'phone_number' => $customer->phone ?? null,
            ]);
            if ($c) {
                $payload['customer'] = $c;
            }
        }

        $res = $this->request('post', '/checkout', $payload);
        $data = $res->json();

        if (!$res->successful() || empty($data['id']) || empty($data['url'])) {
            Log::warning('Nomod create checkout failed', [
                'order_id' => $order->id,
                'http_status' => $res->status(),
                'error_code' => $data['error']['code'] ?? null,
            ]);
            throw new PaymentException('Payment gateway rejected the checkout request');
        }

        return new CheckoutSession((string) $data['id'], (string) $data['url']);
    }

    public function retrieveCheckout(string $checkoutId): CheckoutStatus
    {
        $res = $this->request('get', '/checkout/' . rawurlencode($checkoutId));

        if (!$res->successful()) {
            throw new PaymentException('Could not retrieve checkout from payment gateway');
        }

        $data = $res->json();
        $charge = collect($data['charges'] ?? [])->first();

        return new CheckoutStatus(
            status: self::STATUS_MAP[$data['status'] ?? ''] ?? CheckoutStatus::PENDING,
            amount: isset($data['amount']) ? (float) $data['amount'] : null,
            currency: isset($data['currency']) ? strtoupper($data['currency']) : null,
            chargeId: $charge['id'] ?? null,
            paymentMethod: $charge['payment_method'] ?? null,
            referenceId: $data['reference_id'] ?? null,
        );
    }

    public function referenceFor(Order $order): string
    {
        return 'N8-' . $order->id;
    }

    private function request(string $method, string $path, array $body = [])
    {
        if (!$this->isConfigured()) {
            throw new PaymentException('Nomod is not configured on the server');
        }

        try {
            $http = Http::baseUrl(rtrim(config('payments.nomod.base_url'), '/'))
                ->withHeaders(['X-API-KEY' => config('payments.nomod.api_key')])
                ->acceptJson()
                ->asJson()
                ->timeout(config('payments.nomod.timeout', 15));

            return $method === 'get' ? $http->get($path) : $http->post($path, $body);
        } catch (ConnectionException $e) {
            throw new PaymentException('Payment gateway timed out', 0, $e);
        }
    }

    private function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
