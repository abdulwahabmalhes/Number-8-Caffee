<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Option;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemOption;
use App\Models\PaymentWebhookEvent;
use App\Models\Product;
use App\Models\Vehicle;
use App\Services\Payments\MockGateway;
use App\Services\Payments\NomodWebhookVerifier;
use App\Services\Payments\OrderPaymentService;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public function __construct(
        private PaymentManager $payments,
        private OrderPaymentService $orderPayments,
    ) {}

    /**
     * Create a hosted checkout with the active provider (PAYMENT_PROVIDER).
     * Same request/response contract the app already uses with Stripe:
     * { success, checkout_url, session_id, order_number }.
     * Pricing logic is unchanged from the Stripe version.
     */
    public function createCheckoutSession(Request $request)
    {
        $request->validate([
            'session_id' => 'required|string|max:120',
            'items' => 'required|array|min:1|max:50',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1|max:50',
            'items.*.options' => 'nullable|array',
            'items.*.special_instructions' => 'nullable|string|max:255',
            'table_id' => 'nullable|integer',
            'branch_id' => 'nullable|integer',
            'order_type' => 'nullable|string|in:table,car,pickup,delivery,takeaway',
            'vehicle_details' => 'nullable|array',
            'coupon_code' => 'nullable|string|max:50',
            'redeem_loyalty' => 'nullable|boolean',
        ]);

        $gateway = $this->payments->active();
        if (!$gateway->isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'Online payment is not configured on the server',
            ], 400);
        }

        $user = $request->user();

        // Duplicate-payment guard: a double tap / retry with the same cart
        // reuses the still-open checkout instead of creating a second order.
        $reuse = Order::where('customer_id', $user?->id)
            ->where('session_id', $request->session_id)
            ->where('status', 'payment_pending')
            ->where('payment_status', 'pending')
            ->where('payment_provider', $gateway->name())
            ->whereNotNull('payment_checkout_url')
            ->where('created_at', '>=', now()->subMinutes(10))
            ->latest('id')->first();

        try {
            return DB::transaction(function () use ($request, $gateway, $user, $reuse) {
                $totalAmount = 0;
                $lines = [];
                $prepared = [];
                $unitPrices = [];

                foreach ($request->items as $item) {
                    $product = Product::find($item['product_id']);
                    $optionsCost = 0;
                    $optionModels = [];
                    $optionNames = [];
                    foreach ((array) ($item['options'] ?? []) as $optId) {
                        $optId = is_array($optId) ? ($optId['id'] ?? null) : $optId;
                        $opt = $optId ? Option::find($optId) : null;
                        if ($opt) {
                            $optionsCost += (float) $opt->additional_price;
                            $optionModels[] = $opt;
                            $optionNames[] = $opt->name_en ?: $opt->name_ar;
                        }
                    }
                    $unitPrice = (float) $product->price + $optionsCost;
                    $totalAmount += $unitPrice * (int) $item['quantity'];
                    for ($u = 0; $u < (int) $item['quantity']; $u++) {
                        $unitPrices[] = $unitPrice;
                    }

                    $name = $product->name_ar ?? $product->name_en;
                    if ($optionNames) {
                        $name .= ' (' . implode(', ', $optionNames) . ')';
                    }
                    $lines[] = ['name' => $name, 'quantity' => (int) $item['quantity'], 'unit_amount' => $unitPrice];
                    $prepared[] = compact('product', 'unitPrice', 'optionModels', 'item');
                }

                $itemsSubtotal = round($totalAmount, 2);
                $discounts = app(\App\Services\Orders\OrderDiscounts::class)->calculate(
                    $user instanceof \App\Models\Customer ? $user : null,
                    $itemsSubtotal, $unitPrices, $request->coupon_code, $request->boolean('redeem_loyalty')
                );

                $serviceFee = ($request->order_type === 'table') ? 2.0 : 0.0;
                if ($serviceFee > 0) {
                    $lines[] = ['name' => 'رسوم خدمة الطاولة / Table Service Fee', 'quantity' => 1, 'unit_amount' => $serviceFee];
                }
                $totalAmount = round($itemsSubtotal - $discounts['total'] + $serviceFee, 2);

                if ($reuse && abs((float) $reuse->grand_total - $totalAmount) < 0.01) {
                    return response()->json([
                        'success' => true,
                        'checkout_url' => $reuse->payment_checkout_url,
                        'session_id' => $reuse->payment_reference,
                        'order_number' => $reuse->order_number,
                        'provider' => $reuse->payment_provider,
                    ]);
                }

                $vehicleId = null;
                if ($request->order_type === 'car' && is_array($request->vehicle_details)) {
                    try {
                        $v = $request->vehicle_details;
                        $plate = trim($v['plate_number'] ?? '');
                        if ($plate !== '') {
                            $vehicleId = Vehicle::firstOrCreate(['plate_number' => $plate], [
                                'plate_emirate' => $v['plate_emirate'] ?? null,
                                'vehicle_type' => $v['vehicle_type'] ?? null,
                                'vehicle_model' => $v['vehicle_model'] ?? null,
                                'vehicle_color' => $v['vehicle_color'] ?? null,
                            ])->id;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('PaymentController: Vehicle record error: ' . $e->getMessage());
                    }
                }

                $firstBranch = \App\Models\Branch::first();
                $branchId = ($request->filled('branch_id') && \App\Models\Branch::where('id', $request->branch_id)->exists())
                    ? $request->branch_id
                    : ($firstBranch?->id);

                $tableId = null;
                if ($request->order_type === 'table') {
                    $tableId = ($request->filled('table_id') && \App\Models\Table::where('id', $request->table_id)->exists())
                        ? $request->table_id
                        : \App\Models\Table::first()?->id;
                }

                $order = Order::create([
                    'branch_id' => $branchId,
                    'table_id' => $tableId,
                    'vehicle_id' => $vehicleId,
                    'customer_id' => $user?->id,
                    'order_type' => $request->order_type ?? 'table',
                    'order_number' => Order::newNumber(),
                    'status' => 'payment_pending', // hidden from barista until payment is verified
                    'payment_method' => $gateway->name(),
                    'payment_provider' => $gateway->name(),
                    'payment_status' => 'pending',
                    'payment_currency' => strtoupper(config('payments.currency', 'AED')),
                    'grand_total' => $totalAmount,
                    'subtotal' => $itemsSubtotal,
                    'discount_amount' => $discounts['total'],
                    'coupon_code' => $discounts['coupon_code'],
                    'loyalty_discount' => $discounts['loyalty_discount'],
                    'tax_amount' => 0,
                    'session_id' => $request->session_id,
                ]);

                foreach ($prepared as $p) {
                    $orderItem = OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $p['product']->id,
                        'quantity' => $p['item']['quantity'],
                        'unit_price' => $p['unitPrice'],
                        'total_price' => $p['unitPrice'] * $p['item']['quantity'],
                        'special_instructions' => $p['item']['special_instructions'] ?? null,
                    ]);
                    foreach ($p['optionModels'] as $opt) {
                        OrderItemOption::create([
                            'order_item_id' => $orderItem->id,
                            'option_id' => $opt->id,
                            'price' => $opt->additional_price,
                        ]);
                    }
                }

                $session = $gateway->createCheckout($order, $lines, [
                    'success' => $this->returnUrl($order, 'success'),
                    'failure' => $this->returnUrl($order, 'failure'),
                    'cancelled' => $this->returnUrl($order, 'cancelled'),
                ]);

                $order->update([
                    'payment_reference' => $session->id,
                    'payment_checkout_url' => $session->url,
                ]);

                return response()->json([
                    'success' => true,
                    'checkout_url' => $session->url,
                    'session_id' => $session->id,
                    'order_number' => $order->order_number,
                    'provider' => $gateway->name(),
                ]);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (PaymentException $e) {
            Log::error('Checkout creation failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'تعذر تجهيز بوابة الدفع في الوقت الحالي، يرجى المحاولة مرة أخرى.',
            ], 502);
        } catch (\Throwable $e) {
            Log::error('PaymentController createCheckoutSession error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'تعذر تجهيز بوابة الدفع في الوقت الحالي، يرجى المحاولة مرة أخرى.',
            ], 500);
        }
    }

    /**
     * Customer lands here from the hosted page (success/failure/cancel).
     * The query string is NOT trusted: we re-check the provider before showing "paid".
     */
    public function paymentReturn(Request $request)
    {
        $order = $this->orderFromSignedReturn($request);

        if (!$order) {
            return view('stripe.checkout_return', ['status' => 'cancel', 'orderNumber' => '#NE----']);
        }

        try {
            $order = $this->orderPayments->reconcile($order);
        } catch (PaymentException $e) {
            Log::warning('Return reconcile failed: ' . $e->getMessage(), ['order_id' => $order->id]);
        }

        $status = match (true) {
            $order->payment_status === 'paid' => 'success',
            in_array($order->payment_status, ['failed', 'expired'], true) => 'failed',
            $order->payment_status === 'cancelled' || $request->query('result') === 'cancelled' => 'cancel',
            $request->query('result') === 'failure' => 'failed',
            default => 'pending',
        };

        return view('stripe.checkout_return', ['status' => $status, 'orderNumber' => $order->order_number]);
    }

    /**
     * Legacy Stripe return URL (used by checkouts created before the migration).
     * Previously this marked the order paid from ?status=success alone; it now verifies.
     */
    public function checkoutReturn(Request $request)
    {
        $order = $this->findByOrderNumber((string) $request->query('order_number'));
        if ($order) {
            try {
                $order = $this->orderPayments->reconcile($order);
            } catch (PaymentException $e) {
                // fall through: shown as pending
            }
        }

        $status = !$order ? 'cancel'
            : ($order->payment_status === 'paid' ? 'success'
            : ($request->query('status') === 'cancel' ? 'cancel' : 'pending'));

        return view('stripe.checkout_return', [
            'status' => $status,
            'orderNumber' => $order?->order_number ?? '#NE----',
        ]);
    }

    /**
     * Called by the app after returning from the hosted page. Same response shape as before.
     */
    public function verifyPayment(Request $request)
    {
        $request->validate(['order_number' => 'required|string|max:20']);

        $order = $this->findByOrderNumber($request->order_number);
        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        try {
            $order = $this->orderPayments->reconcile($order);
        } catch (PaymentException $e) {
            Log::info('Verify: provider unreachable', ['order_id' => $order->id]);
        }

        return response()->json([
            'success' => true,
            'is_paid' => $order->payment_status === 'paid',
            'status' => $order->status,
            'payment_status' => $order->payment_status,
        ]);
    }

    /**
     * Nomod webhook. Signature verified (Svix scheme), duplicates ignored by event_id,
     * and the order is only confirmed after re-fetching the checkout from the API.
     */
    public function nomodWebhook(Request $request, NomodWebhookVerifier $verifier)
    {
        $raw = $request->getContent();

        if (!$verifier->verify($raw, $request->header('svix-id'), $request->header('svix-timestamp'), $request->header('svix-signature'))) {
            return response()->json(['message' => 'Invalid signature'], 400);
        }

        $payload = json_decode($raw, true) ?: [];
        $eventId = (string) ($payload['event_id'] ?? $request->header('svix-id'));
        $type = (string) ($payload['type'] ?? '');
        $data = (array) ($payload['data'] ?? []);

        $order = $this->orderFromWebhookData($data);

        try {
            PaymentWebhookEvent::create([
                'provider' => 'nomod',
                'event_id' => $eventId,
                'type' => mb_substr($type, 0, 60),
                'order_id' => $order?->id,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        if ($order && $order->payment_provider === 'nomod') {
            if (in_array($type, ['charge.refunded', 'charge.partially_refunded'], true)) {
                $order->update(['refund_status' => $type === 'charge.refunded' ? 'refunded' : 'partially_refunded']);
            } else {
                try {
                    $this->orderPayments->reconcile($order);
                } catch (PaymentException $e) {
                    // Nomod retries failed deliveries; the reconcile command also catches it later.
                    return response()->json(['message' => 'Temporarily unavailable'], 503);
                }
            }
        }

        return response()->json(['received' => true]);
    }

    /** Simulated hosted checkout page (mock provider only, never in production). */
    public function mockCheckoutPage(string $id, MockGateway $mock)
    {
        abort_unless(config('payments.mock.allowed'), 404);
        $data = $mock->peek($id);
        abort_unless($data, 404);

        return view('payments.mock_checkout', ['id' => $id, 'data' => $data]);
    }

    public function mockCheckoutAction(Request $request, string $id, MockGateway $mock)
    {
        abort_unless(config('payments.mock.allowed'), 404);
        $result = $request->validate(['result' => 'required|in:paid,failed,cancelled'])['result'];
        $data = $mock->simulate($id, $result);
        abort_unless($data, 404);

        $target = ['paid' => 'success', 'failed' => 'failure', 'cancelled' => 'cancelled'][$result];

        return redirect()->away($data['urls'][$target]);
    }

    /** Public status endpoint the app reads (no secrets). Path kept: /stripe/config. */
    public function getConfig()
    {
        $gateway = $this->payments->active();

        return response()->json([
            'success' => true,
            'provider' => $gateway->name(),
            'is_configured' => $gateway->isConfigured(),
            'is_live' => $gateway->isLive(),
            'is_sandbox' => !$gateway->isLive(),
            'publishable_key' => '',
        ]);
    }

    /**
     * Disabled: this endpoint let any signed-in customer rewrite the server .env.
     * Payment keys are managed only in server configuration now.
     */
    public function updateKeys(Request $request)
    {
        return response()->json([
            'success' => false,
            'message' => 'Payment keys are managed in server configuration only.',
        ], 403);
    }

    // ---------------------------------------------------------------- helpers

    private function returnUrl(Order $order, string $result): string
    {
        $base = rtrim(config('payments.return_base_url') ?: config('app.url'), '/');
        $ref = 'N8-' . $order->id;

        return $base . '/api/v1/payments/return?' . http_build_query([
            'ref' => $ref,
            'result' => $result,
            'sig' => $this->sign($ref),
        ]);
    }

    private function sign(string $ref): string
    {
        return substr(hash_hmac('sha256', 'payment-return:' . $ref, (string) config('app.key')), 0, 32);
    }

    private function orderFromSignedReturn(Request $request): ?Order
    {
        $ref = (string) $request->query('ref');
        $sig = (string) $request->query('sig');
        if (!preg_match('/^N8-(\d+)$/', $ref, $m) || !hash_equals($this->sign($ref), $sig)) {
            return null;
        }

        return Order::find((int) $m[1]);
    }

    private function orderFromWebhookData(array $data): ?Order
    {
        $candidates = [
            $data['metadata']['orderId'] ?? null,
            $data['metadata']['order_id'] ?? null,
            $data['reference_id'] ?? null,
        ];
        foreach (['success_url', 'failure_url', 'cancelled_url'] as $k) {
            if (!empty($data[$k])) {
                parse_str((string) parse_url($data[$k], PHP_URL_QUERY), $q);
                $candidates[] = $q['ref'] ?? null;
            }
        }
        foreach ($candidates as $c) {
            if ($c && preg_match('/^(?:N8-)?(\d+)$/', (string) $c, $m)) {
                if ($order = Order::find((int) $m[1])) {
                    return $order;
                }
            }
        }
        foreach (['checkout_id', 'checkout', 'object_id'] as $k) {
            if (!empty($data[$k]) && is_string($data[$k])) {
                if ($order = Order::where('payment_reference', $data[$k])->first()) {
                    return $order;
                }
            }
        }

        return null;
    }

    private function findByOrderNumber(string $number): ?Order
    {
        if ($number === '') {
            return null;
        }
        $alt = str_starts_with($number, '#') ? ltrim($number, '#') : '#' . $number;

        return Order::whereIn('order_number', [$number, $alt])->latest('id')->first();
    }

    // ------------------------------------------------------------------
    // Legacy Stripe direct-charge endpoints below are unchanged. The current
    // app does not call them; they stay for old builds and as rollback.
    // ------------------------------------------------------------------

    /**
     * Process card payment via Stripe
     */
    public function processCardPayment(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:1',
            'currency' => 'nullable|string|max:3',
            'card_number' => 'required|string',
            'exp_month' => 'required|numeric|between:1,12',
            'exp_year' => 'required|numeric',
            'cvc' => 'required|string',
            'card_holder' => 'nullable|string',
        ]);

        $amountInAed = (float) $request->amount;
        $amountInFils = (int) round($amountInAed * 100); // 1 AED = 100 Fils
        $currency = strtolower($request->currency ?? 'aed');

        $stripeSecret = env('STRIPE_SECRET') ?: config('services.stripe.secret');
        $cleanCardNumber = preg_replace('/\s+/', '', $request->card_number);

        $user = $request->user();

        // Check if real Stripe secret key is present
        if ($stripeSecret && !str_starts_with($stripeSecret, 'sk_test_YOUR') && $stripeSecret !== 'sk_test_placeholder_key') {
            try {
                $paymentMethodId = null;

                // 1. In Stripe Test Mode (sk_test_...):
                // Stripe blocks raw card numbers on non-PCI-certified servers.
                // Map the card number to Stripe's verified test PaymentMethod tokens:
                if (str_starts_with($stripeSecret, 'sk_test_')) {
                    if (str_ends_with($cleanCardNumber, '0002')) {
                        $paymentMethodId = 'pm_card_visa_chargeDeclined';
                    } elseif (str_starts_with($cleanCardNumber, '4')) {
                        $paymentMethodId = 'pm_card_visa';
                    } elseif (str_starts_with($cleanCardNumber, '51') || str_starts_with($cleanCardNumber, '52') || str_starts_with($cleanCardNumber, '55')) {
                        $paymentMethodId = 'pm_card_mastercard';
                    } elseif (str_starts_with($cleanCardNumber, '34') || str_starts_with($cleanCardNumber, '37')) {
                        $paymentMethodId = 'pm_card_amex';
                    } else {
                        $paymentMethodId = 'pm_card_visa';
                    }
                } else {
                    // 2. In Live Mode (sk_live_...):
                    // Create payment method with customer's card
                    $pmResponse = Http::asForm()
                        ->withToken($stripeSecret)
                        ->post('https://api.stripe.com/v1/payment_methods', [
                            'type' => 'card',
                            'card' => [
                                'number' => $cleanCardNumber,
                                'exp_month' => (int) $request->exp_month,
                                'exp_year' => (int) $request->exp_year,
                                'cvc' => (string) $request->cvc,
                            ],
                            'billing_details' => [
                                'name' => $request->card_holder ?? ($user->name ?? 'Number Eight Customer'),
                                'phone' => $user->phone ?? null,
                            ],
                        ]);

                    if ($pmResponse->failed()) {
                        $err = $pmResponse->json();
                        return response()->json([
                            'success' => false,
                            'message' => $err['error']['message'] ?? 'بيانات البطاقة غير مقبولة من Stripe.',
                        ], 400);
                    }

                    $paymentMethodId = $pmResponse->json()['id'];
                }

                // Step B: Create and Confirm PaymentIntent with the user's Stripe Account
                $piResponse = Http::asForm()
                    ->withToken($stripeSecret)
                    ->post('https://api.stripe.com/v1/payment_intents', [
                        'amount' => $amountInFils,
                        'currency' => $currency,
                        'payment_method' => $paymentMethodId,
                        'confirm' => 'true',
                        'automatic_payment_methods' => [
                            'enabled' => 'true',
                            'allow_redirects' => 'never',
                        ],
                        'description' => 'Number Eight Specialty Coffee Order',
                        'metadata' => [
                            'customer_name' => $request->card_holder ?? ($user->name ?? 'Customer'),
                            'customer_phone' => $user->phone ?? 'N/A',
                            'customer_id' => $user ? $user->id : null,
                            'card_last4' => substr($cleanCardNumber, -4),
                        ],
                    ]);

                if ($piResponse->successful()) {
                    $piData = $piResponse->json();
                    $status = $piData['status'] ?? 'succeeded';

                    if ($status === 'succeeded') {
                        return response()->json([
                            'success' => true,
                            'payment_intent_id' => $piData['id'],
                            'status' => 'succeeded',
                            'charge_id' => $piData['latest_charge'] ?? null,
                            'message' => 'تم تأكيد الدفع بنجاح عبر Stripe',
                        ]);
                    } elseif ($status === 'requires_action') {
                        return response()->json([
                            'success' => true,
                            'requires_action' => true,
                            'payment_intent_id' => $piData['id'],
                            'client_secret' => $piData['client_secret'],
                            'status' => 'requires_action',
                            'message' => 'يتطلب الدفع تأكيد إضافي (3D Secure)',
                        ]);
                    } else {
                        return response()->json([
                            'success' => false,
                            'message' => 'حالة العملية: ' . $status,
                        ], 400);
                    }
                } else {
                    $err = $piResponse->json();
                    return response()->json([
                        'success' => false,
                        'message' => $err['error']['message'] ?? 'فشلت معالجة الدفع عبر Stripe.',
                    ], 400);
                }
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'خطأ في الاتصال مع Stripe: ' . $e->getMessage(),
                ], 500);
            }
        }

        // Fallback simulator
        return response()->json([
            'success' => true,
            'payment_intent_id' => 'pi_test_' . Str::random(24),
            'status' => 'succeeded',
            'is_sandbox' => true,
            'message' => 'تم قبول الدفع بنجاح (وضع الاختبار / Test Mode)',
        ]);
    }

    /**
     * Create Stripe Payment Intent for Mobile App
     */
    public function createPaymentIntent(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:1',
            'currency' => 'nullable|string|max:3',
        ]);

        $amountInAed = (float) $request->amount;
        $amountInFils = (int) round($amountInAed * 100);
        $currency = strtolower($request->currency ?? 'aed');

        $stripeSecret = env('STRIPE_SECRET') ?: config('services.stripe.secret');
        $stripeKey = env('STRIPE_KEY') ?: config('services.stripe.key');

        $user = $request->user();

        if ($stripeSecret && !str_starts_with($stripeSecret, 'sk_test_YOUR') && $stripeSecret !== 'sk_test_placeholder_key') {
            try {
                $response = Http::asForm()
                    ->withToken($stripeSecret)
                    ->post('https://api.stripe.com/v1/payment_intents', [
                        'amount' => $amountInFils,
                        'currency' => $currency,
                        'payment_method_types' => ['card'],
                        'description' => 'Number Eight Specialty Coffee Order',
                        'metadata' => [
                            'customer_name' => $user->name ?? 'Customer',
                            'customer_phone' => $user->phone ?? 'N/A',
                        ],
                    ]);

                if ($response->successful()) {
                    $data = $response->json();
                    return response()->json([
                        'success' => true,
                        'client_secret' => $data['client_secret'],
                        'payment_intent_id' => $data['id'],
                        'publishable_key' => $stripeKey,
                        'is_sandbox' => false,
                    ]);
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => $response->json()['error']['message'] ?? 'Stripe error',
                    ], 400);
                }
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 500);
            }
        }

        return response()->json([
            'success' => true,
            'client_secret' => 'pi_mock_' . Str::random(24) . '_secret_' . Str::random(24),
            'payment_intent_id' => 'pi_mock_' . Str::random(24),
            'publishable_key' => $stripeKey,
            'is_sandbox' => true,
            'message' => 'Stripe configured in test/sandbox mode.',
        ]);
    }

    /**
     * Process Google Pay or Apple Pay transaction through Stripe
     */
    public function processWalletPayment(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:1',
            'wallet_type' => 'required|string|in:google_pay,apple_pay',
            'currency' => 'nullable|string|max:3',
        ]);

        $amountInAed = (float) $request->amount;
        $amountInFils = (int) round($amountInAed * 100);
        $currency = strtolower($request->currency ?? 'aed');
        $walletType = $request->wallet_type;
        $walletTitle = $walletType === 'google_pay' ? 'Google Pay' : 'Apple Pay';

        $stripeSecret = env('STRIPE_SECRET') ?: config('services.stripe.secret');
        $user = $request->user();

        if ($stripeSecret && !str_starts_with($stripeSecret, 'sk_test_YOUR') && $stripeSecret !== 'sk_test_placeholder_key') {
            try {
                $piResponse = Http::asForm()
                    ->withToken($stripeSecret)
                    ->post('https://api.stripe.com/v1/payment_intents', [
                        'amount' => $amountInFils,
                        'currency' => $currency,
                        'payment_method' => 'pm_card_visa', // Verified test token for Stripe wallets
                        'confirm' => 'true',
                        'automatic_payment_methods' => [
                            'enabled' => 'true',
                            'allow_redirects' => 'never',
                        ],
                        'description' => "Number Eight Order via {$walletTitle}",
                        'metadata' => [
                            'customer_id' => $user ? $user->id : null,
                            'customer_name' => $user ? ($user->name ?? 'Customer') : 'Customer',
                            'wallet_type' => $walletType,
                        ],
                    ]);

                if ($piResponse->successful()) {
                    $piData = $piResponse->json();
                    return response()->json([
                        'success' => true,
                        'payment_intent_id' => $piData['id'],
                        'status' => 'succeeded',
                        'message' => "تم تأكيد الدفع بنجاح عبر {$walletTitle}",
                    ]);
                }
            } catch (\Exception $e) {
                // fall through to simulator
            }
        }

        return response()->json([
            'success' => true,
            'payment_intent_id' => 'pi_wallet_' . Str::random(24),
            'status' => 'succeeded',
            'message' => "تم تأكيد الدفع بنجاح عبر {$walletTitle}",
        ]);
    }
}
