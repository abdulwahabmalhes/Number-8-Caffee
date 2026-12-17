<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Offer;

class OfferApiController extends Controller
{
    public function index()
    {
        $offers = Offer::where('is_active', true)
            ->where(function($q) {
                $q->whereNull('expires_at')
                  ->orWhere('expires_at', '>=', now()->toDateString());
            })
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $offers
        ]);
    }

    public function validateCoupon(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'subtotal' => 'nullable|numeric',
        ]);

        $subtotal = (float) ($request->subtotal ?? 0);
        $res = app(\App\Services\Orders\CouponService::class)->evaluate($request->code, $subtotal);
        if (isset($res['error'])) {
            return response()->json(['success' => false, 'message' => $res['error']], 422);
        }
        $offer = $res['offer'];
        $discount = $res['discount'];

        return response()->json([
            'success' => true,
            'message' => 'تم تطبيق كود الخصم بنجاح',
            'coupon_code' => $offer->coupon_code,
            'discount_type' => $offer->discount_type,
            'discount_value' => $offer->discount_value,
            'discount_amount' => $discount,
            'offer_title' => $offer->title_ar ?: $offer->title_en,
        ]);
    }
}

