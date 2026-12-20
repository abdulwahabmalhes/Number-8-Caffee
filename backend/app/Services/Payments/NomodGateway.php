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
                // Nomod: metadata keys must be alphanumeric (no underscores).
                'orderId' => (string) $order->id,
                'orderNumber' => (string) $order->order_number,
            ],
        ];

        // 'customer' is deliberately not sent: Nomod makes email, first_name, last_name and
        // phone_number all mandatory inside it, and the app only collects a phone number.

        $res = $this->request('post', '/checkout', $payload);
        $data = $res->json();

        if (!$res->successful() || empty($data['id']) || empty($data['url'])) {
            // error level: production runs with LOG_LEVEL=error and this must be visible.
            Log::error('Nomod create checkout failed', [
                'order_id' => $order->id,
                'http_status' => $res->status(),
                'error_code' => $data['error']['code'] ?? null,
                'error_message' => mb_substr((string) ($data['error']['message'] ?? ''), 0, 300),
            ]);
            throw new PaymentException('Payment gateway rejected the checkout request');
        }

        return new CheckoutSession((string) $data['id'], (string) $data['url']);
    }

    /**
     * Creates a 10.00 checkout (nobody is charged) and deletes it, to check the key and connection.
     *
     * @return array{ok: bool, http_status: int, error_code: ?string, error_message: ?string, deleted: bool}
     */
    public function diagnose(): array
    {
        $url = rtrim((string) config('app.url'), '/');
        $res = $this->request('post', '/checkout', [
            'reference_id' => 'N8-DIAGNOSE-' . time(),
            'amount' => '10.00',
            'currency' => strtoupper(config('payments.currency', 'AED')),
            'items' => [[
                'item_id' => '1', 'name' => 'Connection test', 'quantity' => 1,
                'unit_amount' => '10.00', 'total_amount' => '10.00', 'net_amount' => '10.00',
            ]],
            'discount' => '0.00',
            'success_url' => $url,
            'failure_url' => $url,
            'cancelled_url' => $url,
        ]);
        $data = $res->json();
        $ok = $res->successful() && !empty($data['id']) && !empty($data['url']);

        return [
            'ok' => $ok,
            'http_status' => $res->status(),
            'error_code' => $data['error']['code'] ?? null,
            'error_message' => $data['error']['message'] ?? null,
            'deleted' => $ok && $this->request('delete', '/checkout/' . rawurlencode((string) $data['id']))->successful(),
        ];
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

            return match ($method) {
                'get' => $http->get($path),
                'delete' => $http->delete($path),
                default => $http->post($path, $body),
            };
        } catch (ConnectionException $e) {
            throw new PaymentException('Payment gateway timed out', 0, $e);
        }
    }

    private function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
