<?php

namespace App\Services\Orders;

use App\Models\Customer;

/**
 * Server-side discounts for a cart (coupon + loyalty free cup).
 * The app only sends the coupon code / redeem flag; amounts are never trusted from it.
 */
class OrderDiscounts
{
    public function __construct(private CouponService $coupons, private LoyaltyService $loyalty) {}

    /**
     * @param  float[]  $unitPrices  one entry per unit in the cart
     * @return array{coupon_code: ?string, coupon_discount: float, loyalty_discount: float, total: float}
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function calculate(?Customer $customer, float $subtotal, array $unitPrices, ?string $couponCode, bool $redeemLoyalty): array
    {
        $couponDiscount = 0.0;
        $appliedCode = null;

        if (trim((string) $couponCode) !== '') {
            $res = $this->coupons->evaluate($couponCode, $subtotal);
            if (isset($res['error'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['coupon_code' => $res['error']]);
            }
            $couponDiscount = $res['discount'];
            $appliedCode = $res['offer']->coupon_code;
        }

        $loyaltyDiscount = 0.0;
        if ($redeemLoyalty && $customer) {
            $loyaltyDiscount = $this->loyalty->rewardDiscount($customer, $unitPrices);
            if ($loyaltyDiscount <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['redeem_loyalty' => 'لا يوجد كوب مجاني متاح حالياً']);
            }
        }

        $total = round(min($subtotal, $couponDiscount + $loyaltyDiscount), 2);

        return [
            'coupon_code' => $appliedCode,
            'coupon_discount' => $couponDiscount,
            'loyalty_discount' => round(min($loyaltyDiscount, $subtotal - min($subtotal, $couponDiscount)), 2),
            'total' => $total,
        ];
    }
}
