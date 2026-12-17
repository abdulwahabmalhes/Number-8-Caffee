<?php

namespace App\Services\Payments;

use App\Models\Order;

interface PaymentGateway
{
    /** Short provider key stored on orders.payment_provider (nomod, mock, stripe). */
    public function name(): string;

    public function isConfigured(): bool;

    public function isLive(): bool;

    /**
     * Create a hosted checkout for an order whose total was computed on the server.
     *
     * @param  array<int, array{name: string, quantity: int, unit_amount: float}>  $lines
     * @param  array{success: string, failure: string, cancelled: string}  $urls
     */
    public function createCheckout(Order $order, array $lines, array $urls): CheckoutSession;

    /** Fetch the checkout from the provider. Never trust anything the client sent. */
    public function retrieveCheckout(string $checkoutId): CheckoutStatus;
}
