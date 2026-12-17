<?php

namespace App\Services\Payments;

class PaymentManager
{
    /** Gateway for new checkouts, chosen by PAYMENT_PROVIDER (feature flag). */
    public function active(): PaymentGateway
    {
        return $this->driver(config('payments.provider', 'mock'));
    }

    /** Gateway that created a given order (for verification of older orders). */
    public function driver(?string $name): PaymentGateway
    {
        return match ($name) {
            'nomod' => app(NomodGateway::class),
            'stripe' => app(StripeGateway::class),
            'mock' => app(MockGateway::class),
            default => throw new PaymentException("Unknown payment provider [{$name}]"),
        };
    }
}
