<?php

namespace App\Services\Payments;

/**
 * Provider checkout state, normalised to our internal payment states:
 * pending, paid, failed, cancelled, expired, refunded, partially_refunded.
 */
final class CheckoutStatus
{
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';
    public const REFUNDED = 'refunded';
    public const PARTIALLY_REFUNDED = 'partially_refunded';

    public function __construct(
        public readonly string $status,
        public readonly ?float $amount,
        public readonly ?string $currency,
        public readonly ?string $chargeId = null,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $referenceId = null,
    ) {}

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }
}
