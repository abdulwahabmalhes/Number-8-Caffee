<?php

namespace App\Services\Orders;

use App\Models\Offer;

/** Single source of truth for coupon rules (validation endpoint + both checkouts). */
class CouponService
{
    /**
     * @return array{offer: Offer, discount: float}|array{error: string}
     */
    public function evaluate(?string $code, float $subtotal): array
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '') {
            return ['error' => 'كود الخصم غير صالح أو منتهي الصلاحية'];
        }

        $offer = Offer::where('is_active', true)
            ->whereRaw('UPPER(coupon_code) = ?', [$code])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhereDate('expires_at', '>=', now()->toDateString()))
            ->first();

        if (!$offer) {
            return ['error' => 'كود الخصم غير صالح أو منتهي الصلاحية'];
        }

        if ($offer->min_order_amount > 0 && $subtotal < (float) $offer->min_order_amount) {
            return ['error' => "الحد الأدنى لتطبيق هذا الكوبون هو {$offer->min_order_amount} درهم"];
        }

        $discount = $offer->discount_type === 'percentage'
            ? round($subtotal * (float) $offer->discount_value / 100, 2)
            : min($subtotal, (float) $offer->discount_value);

        return ['offer' => $offer, 'discount' => round(max(0, min($discount, $subtotal)), 2)];
    }
}
