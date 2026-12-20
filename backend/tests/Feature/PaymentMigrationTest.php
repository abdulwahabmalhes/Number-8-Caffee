<?php

namespace Tests\Feature;

use App\Events\OrderCreated;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Services\Payments\MockGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private Product $product;

    private const WEBHOOK_SECRET = 'whsec_dGVzdC1zZWNyZXQtZm9yLW51bWJlci1laWdodA==';

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([OrderCreated::class]);
        \Illuminate\Database\Eloquent\Model::unguard();

        Branch::create(['name_ar' => 'الفرع', 'name_en' => 'Main']);
        $cat = Category::create(['name_ar' => 'قهوة', 'name_en' => 'Coffee']);
        $this->product = Product::create(['category_id' => $cat->id, 'name_ar' => 'لاتيه', 'name_en' => 'Latte', 'price' => 18.50]);
        $this->customer = Customer::create(['name' => 'Test', 'phone' => '+971500000001']);
        Sanctum::actingAs($this->customer);

        config([
            'payments.currency' => 'AED',
            'payments.nomod.api_key' => 'test-key-not-real',
            'payments.nomod.webhook_secret' => self::WEBHOOK_SECRET,
            'payments.nomod.base_url' => 'https://api.nomod.com/v1',
        ]);
    }

    private function cart(array $extra = []): array
    {
        return array_merge([
            'session_id' => 'sess-1',
            'order_type' => 'car',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ], $extra);
    }

    // ---------------------------------------------------------------- mock provider

    private function mockCheckout(array $cart = []): array
    {
        config(['payments.provider' => 'mock']);
        $res = $this->postJson('/api/v1/payments/checkout', $this->cart($cart))->assertOk()->json();
        $this->assertTrue($res['success']);

        return $res;
    }

    public function test_successful_payment_confirms_order_once(): void
    {
        $res = $this->mockCheckout();
        $order = Order::where('order_number', $res['order_number'])->first();
        $this->assertSame('payment_pending', $order->status);
        $this->assertEquals(37.00, (float) $order->grand_total);

        app(MockGateway::class)->simulate($res['session_id'], 'paid');

        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])
            ->assertJson(['is_paid' => true, 'status' => 'new']);
        // Second verify + legacy path: no second confirmation.
        $this->postJson('/api/v1/stripe/verify-payment', ['order_number' => $res['order_number']])
            ->assertJson(['is_paid' => true]);

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('AED', $order->payment_currency);
        Event::assertDispatchedTimes(OrderCreated::class, 1);
    }

    public function test_table_order_includes_service_fee(): void
    {
        $res = $this->mockCheckout(['order_type' => 'table']);
        $this->assertEquals(39.00, (float) Order::where('order_number', $res['order_number'])->value('grand_total'));
    }

    public function test_failed_payment_is_not_confirmed(): void
    {
        $res = $this->mockCheckout();
        app(MockGateway::class)->simulate($res['session_id'], 'failed');

        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])
            ->assertJson(['is_paid' => false, 'payment_status' => 'failed', 'status' => 'payment_pending']);
        Event::assertNotDispatched(OrderCreated::class);
    }

    public function test_cancelled_checkout(): void
    {
        $res = $this->mockCheckout();
        app(MockGateway::class)->simulate($res['session_id'], 'cancelled');

        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])
            ->assertJson(['is_paid' => false, 'payment_status' => 'cancelled']);
    }

    public function test_expired_checkout(): void
    {
        $res = $this->mockCheckout();
        app(MockGateway::class)->simulate($res['session_id'], 'expired');

        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])
            ->assertJson(['is_paid' => false, 'payment_status' => 'expired']);
    }

    public function test_incorrect_amount_is_rejected(): void
    {
        $res = $this->mockCheckout();
        app(MockGateway::class)->simulate($res['session_id'], 'paid', ['amount' => 1.00]);

        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])
            ->assertJson(['is_paid' => false]);
        $this->assertSame('amount_mismatch', Order::first()->payment_error);
        Event::assertNotDispatched(OrderCreated::class);
    }

    public function test_incorrect_currency_is_rejected(): void
    {
        $res = $this->mockCheckout();
        app(MockGateway::class)->simulate($res['session_id'], 'paid', ['currency' => 'USD']);

        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])
            ->assertJson(['is_paid' => false]);
    }

    public function test_double_tap_reuses_open_checkout(): void
    {
        $first = $this->mockCheckout();
        $second = $this->mockCheckout();

        $this->assertSame($first['order_number'], $second['order_number']);
        $this->assertSame(1, Order::count());
    }

    public function test_retry_after_failure_creates_new_checkout(): void
    {
        $first = $this->mockCheckout();
        app(MockGateway::class)->simulate($first['session_id'], 'failed');
        $this->postJson('/api/v1/payments/verify', ['order_number' => $first['order_number']]);

        $second = $this->mockCheckout();
        $this->assertNotSame($first['order_number'], $second['order_number']);
        app(MockGateway::class)->simulate($second['session_id'], 'paid');
        $this->postJson('/api/v1/payments/verify', ['order_number' => $second['order_number']])
            ->assertJson(['is_paid' => true]);
    }

    public function test_return_page_verifies_and_rejects_tampered_links(): void
    {
        $res = $this->mockCheckout();
        $order = Order::first();

        // Forged "success" link without a valid signature must not confirm anything.
        $this->get('/api/v1/payments/return?ref=N8-' . $order->id . '&result=success&sig=bad')->assertOk();
        $this->assertSame('pending', $order->fresh()->payment_status);

        // Genuine link, but the customer didn't pay: still not confirmed.
        $mock = app(MockGateway::class)->peek($res['session_id']);
        $this->get($mock['urls']['success'])->assertSee('جاري التحقق من الدفع');
        $this->assertSame('pending', $order->fresh()->payment_status);

        app(MockGateway::class)->simulate($res['session_id'], 'paid');
        $this->get($mock['urls']['success'])->assertSee('تم تأكيد الدفع');
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_mock_hosted_page_flow(): void
    {
        $res = $this->mockCheckout();
        $this->get('/api/v1/payments/mock/' . $res['session_id'])->assertOk()->assertSee('37.00');
        $this->post('/api/v1/payments/mock/' . $res['session_id'], ['result' => 'paid'])->assertRedirect();
        $this->assertSame('paid', app(MockGateway::class)->peek($res['session_id'])['status']);
    }

    public function test_mock_provider_refused_in_production(): void
    {
        config(['payments.provider' => 'mock', 'payments.mock.allowed' => false]);
        $this->postJson('/api/v1/payments/checkout', $this->cart())->assertStatus(400);
        $this->assertSame(0, Order::count());
    }

    // ---------------------------------------------------------------- Nomod provider (HTTP faked)

    private function nomodCheckout(string $status = 'created', float $amount = 37.00, string $currency = 'AED'): array
    {
        config(['payments.provider' => 'nomod']);
        Http::fake([
            'api.nomod.com/v1/checkout' => Http::response(['id' => 'chk-123', 'url' => 'https://checkout.nomod.com/chk-123', 'status' => 'created'], 200),
            'api.nomod.com/v1/checkout/chk-123' => Http::response([
                'id' => 'chk-123', 'status' => $status, 'amount' => $amount, 'currency' => $currency,
                'reference_id' => 'N8-1', 'charges' => $status === 'paid' ? [['id' => 'ch-9', 'payment_method' => 'card', 'status' => 'authorised']] : [],
            ], 200),
        ]);

        return $this->postJson('/api/v1/stripe/create-checkout-session', $this->cart())->assertOk()->json();
    }

    public function test_nomod_create_checkout_request_matches_docs(): void
    {
        $res = $this->nomodCheckout();
        $this->assertSame('https://checkout.nomod.com/chk-123', $res['checkout_url']);

        Http::assertSent(function ($req) {
            if ($req->url() !== 'https://api.nomod.com/v1/checkout') {
                return false;
            }
            $b = $req->data();

            return $req->hasHeader('X-API-KEY', 'test-key-not-real')
                && $b['amount'] === '37.00' && $b['currency'] === 'AED'
                && str_starts_with($b['reference_id'], 'N8-')
                && $b['items'][0]['quantity'] === 2 && $b['items'][0]['unit_amount'] === '18.50'
                && str_contains($b['success_url'], '/api/v1/payments/return')
                && isset($b['failure_url'], $b['cancelled_url'])
                // Nomod rejects a partial customer object (email + last_name are mandatory in it).
                && !isset($b['customer'])
                && collect($b['metadata'])->keys()->every(fn ($k) => ctype_alnum($k));
        });

        $order = Order::first();
        $this->assertSame('nomod', $order->payment_provider);
        $this->assertSame('chk-123', $order->payment_reference);
    }

    public function test_nomod_rejection_returns_error_and_leaves_no_order(): void
    {
        config(['payments.provider' => 'nomod']);
        Http::fake(['api.nomod.com/*' => Http::response(['error' => ['code' => 'field_required', 'message' => 'x']], 400)]);

        $this->postJson('/api/v1/payments/checkout', $this->cart())->assertStatus(502)->assertJson(['success' => false]);
        $this->assertSame(0, Order::count());
    }

    public function test_diagnose_command_reports_result_and_deletes_checkout(): void
    {
        Http::fake(['api.nomod.com/*' => Http::sequence()
            ->push(['id' => 'chk-d', 'url' => 'https://checkout.nomod.com/chk-d'], 200)
            ->push(null, 204)
            ->push(['error' => ['code' => 'not_authenticated', 'message' => 'bad key']], 401)]);

        $this->artisan('payments:diagnose')->expectsOutputToContain('OK')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/checkout/chk-d'));
        $this->artisan('payments:diagnose')->expectsOutputToContain('not_authenticated')->assertFailed();
    }

    public function test_nomod_paid_checkout_confirms_order(): void
    {
        $res = $this->nomodCheckout('paid');
        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])->assertJson(['is_paid' => true]);
        $this->assertSame('ch-9', Order::first()->payment_charge_id);
    }

    public function test_nomod_wrong_amount_is_rejected(): void
    {
        $res = $this->nomodCheckout('paid', 10.00);
        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])->assertJson(['is_paid' => false]);
    }

    public function test_nomod_network_timeout_on_create(): void
    {
        config(['payments.provider' => 'nomod']);
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->postJson('/api/v1/payments/checkout', $this->cart())->assertStatus(502)->assertJson(['success' => false]);
        $this->assertSame(0, Order::count(), 'order rolled back when gateway is unreachable');
    }

    public function test_nomod_timeout_on_verify_keeps_order_pending(): void
    {
        $res = $this->nomodCheckout();
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->postJson('/api/v1/payments/verify', ['order_number' => $res['order_number']])
            ->assertOk()->assertJson(['is_paid' => false]);
        $this->assertSame('payment_pending', Order::first()->status);
    }

    public function test_reconcile_command_recovers_closed_app(): void
    {
        $this->nomodCheckout('paid');
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame('paid', Order::first()->payment_status);
    }

    // ---------------------------------------------------------------- webhooks

    private function signedWebhook(array $payload, ?string $secret = null, ?int $ts = null)
    {
        $raw = json_encode($payload);
        $id = 'msg_' . ($payload['event_id'] ?? 'x');
        $ts ??= time();
        $key = base64_decode(substr($secret ?? self::WEBHOOK_SECRET, 6));
        $sig = base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$raw}", $key, true));

        return $this->call('POST', '/api/v1/payments/webhook/nomod', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SVIX_ID' => $id,
            'HTTP_SVIX_TIMESTAMP' => (string) $ts,
            'HTTP_SVIX_SIGNATURE' => 'v1,' . $sig,
        ], $raw);
    }

    private function chargeEvent(string $eventId, string $type = 'charge.completed'): array
    {
        $order = Order::first();

        return ['event_id' => $eventId, 'object_id' => 'ch-9', 'type' => $type, 'data' => [
            'id' => 'ch-9', 'status' => 'completed',
            'success_url' => 'https://example.test/api/v1/payments/return?ref=N8-' . $order->id . '&result=success&sig=x',
        ]];
    }

    public function test_webhook_confirms_order_after_api_check(): void
    {
        $this->nomodCheckout('paid');
        $this->signedWebhook($this->chargeEvent('evt-1'))->assertOk();
        $this->assertSame('paid', Order::first()->payment_status);
        Event::assertDispatchedTimes(OrderCreated::class, 1);
    }

    public function test_duplicate_webhook_is_ignored(): void
    {
        $this->nomodCheckout('paid');
        $this->signedWebhook($this->chargeEvent('evt-dup'))->assertOk();
        $this->signedWebhook($this->chargeEvent('evt-dup'))->assertOk()->assertJson(['duplicate' => true]);
        Event::assertDispatchedTimes(OrderCreated::class, 1);
    }

    public function test_invalid_webhook_signature_is_rejected(): void
    {
        $this->nomodCheckout('paid');
        $this->signedWebhook($this->chargeEvent('evt-bad'), 'whsec_' . base64_encode('wrong-secret'))->assertStatus(400);
        $this->assertSame('pending', Order::first()->payment_status);
    }

    public function test_stale_webhook_timestamp_is_rejected(): void
    {
        $this->nomodCheckout('paid');
        $this->signedWebhook($this->chargeEvent('evt-old'), null, time() - 3600)->assertStatus(400);
    }

    public function test_webhook_cannot_confirm_unpaid_checkout(): void
    {
        $this->nomodCheckout('created');
        $this->signedWebhook($this->chargeEvent('evt-2'))->assertOk();
        $this->assertSame('pending', Order::first()->payment_status);
    }

    public function test_refund_webhook_updates_refund_status(): void
    {
        $this->nomodCheckout('paid');
        $this->signedWebhook($this->chargeEvent('evt-r', 'charge.partially_refunded'))->assertOk();
        $this->assertSame('partially_refunded', Order::first()->refund_status);
    }

    // ---------------------------------------------------------------- legacy / security regressions

    public function test_legacy_stripe_return_no_longer_trusts_query_string(): void
    {
        $order = Order::create([
            'branch_id' => Branch::first()->id, 'order_number' => '#NE1111', 'status' => 'payment_pending', 'payment_method' => 'stripe',
            'payment_provider' => 'stripe', 'payment_status' => 'pending', 'grand_total' => 20,
            'subtotal' => 20, 'tax_amount' => 0, 'order_type' => 'car', 'session_id' => 's',
        ]);

        $this->get('/api/v1/stripe/checkout-return?status=success&order_number=' . urlencode('#NE1111'))->assertOk();
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->get('/api/v1/stripe/checkout-return?status=success')->assertOk();
        $this->assertSame('payment_pending', $order->fresh()->status);
    }

    public function test_historical_stripe_orders_remain_intact(): void
    {
        $order = Order::create([
            'branch_id' => Branch::first()->id, 'order_number' => '#NE2222', 'status' => 'delivered', 'payment_method' => 'stripe',
            'payment_provider' => 'stripe', 'payment_reference' => 'cs_test_abc', 'payment_status' => 'paid',
            'grand_total' => 25, 'subtotal' => 25, 'tax_amount' => 0, 'order_type' => 'table', 'session_id' => 's',
        ]);

        $this->postJson('/api/v1/payments/verify', ['order_number' => '#NE2222'])->assertJson(['is_paid' => true]);
        Http::assertNothingSent();
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_offline_checkout_cannot_self_mark_paid(): void
    {
        $this->postJson('/api/v1/checkout', $this->cart(['payment_method' => 'stripe', 'payment_reference' => 'fake']))
            ->assertStatus(422);
        $this->postJson('/api/v1/checkout', $this->cart(['payment_method' => 'cash']))->assertOk();
        $this->assertSame('pending', Order::first()->payment_status);
    }

    public function test_update_keys_endpoint_is_disabled(): void
    {
        $this->postJson('/api/v1/stripe/update-keys', ['publishable_key' => 'x', 'secret_key' => 'y'])->assertStatus(403);
    }

    public function test_config_endpoint_exposes_no_secrets(): void
    {
        config(['payments.provider' => 'nomod']);
        $json = $this->getJson('/api/v1/payments/config')->assertOk()->json();
        $this->assertSame('nomod', $json['provider']);
        $this->assertStringNotContainsString('test-key-not-real', json_encode($json));
    }
}
