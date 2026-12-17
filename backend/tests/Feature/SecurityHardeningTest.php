<?php

namespace Tests\Feature;

use App\Events\OrderCreated;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Orders\LoyaltyService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Event::fake([OrderCreated::class]);
        Branch::create(['name_ar' => 'الفرع', 'name_en' => 'Main']);
        $cat = Category::create(['name_ar' => 'قهوة', 'name_en' => 'Coffee']);
        $this->product = Product::create(['category_id' => $cat->id, 'name_ar' => 'لاتيه', 'name_en' => 'Latte', 'price' => 20]);
        config(['payments.provider' => 'mock']);
    }

    private function cart(array $extra = []): array
    {
        return array_merge(['session_id' => 's1', 'order_type' => 'car',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]]], $extra);
    }

    // ---------------------------------------------------------------- auth

    public function test_passwordless_phone_login_is_disabled(): void
    {
        Customer::create(['name' => 'Victim', 'phone' => '+971500000009']);
        $this->postJson('/api/v1/auth/login', ['phone' => '+971500000009'])
            ->assertStatus(410)->assertJsonMissing(['token']);
    }

    public function test_server_otp_is_disabled_by_default(): void
    {
        $this->postJson('/api/v1/auth/send-otp', ['phone' => '+971500000009'])->assertStatus(410);
        $this->postJson('/api/v1/auth/verify-otp', ['phone' => '+971500000009', 'otp' => '123456'])->assertStatus(410);
    }

    public function test_server_otp_never_leaks_code_outside_local(): void
    {
        config(['auth.server_otp_enabled' => true, 'app.debug' => true]);
        $res = $this->postJson('/api/v1/auth/send-otp', ['phone' => '+971500000010'])->assertOk();
        $this->assertArrayNotHasKey('dev_otp', $res->json()); // APP_ENV=testing, not local
    }

    public function test_plaintext_otp_in_db_is_not_accepted(): void
    {
        config(['auth.server_otp_enabled' => true]);
        Customer::create(['name' => 'X', 'phone' => '0500000011', 'otp_code' => '123456', 'otp_expires_at' => now()->addMinutes(5)]);
        $this->postJson('/api/v1/auth/verify-otp', ['phone' => '0500000011', 'otp' => '123456'])->assertStatus(422);
    }

    public function test_auth_endpoints_are_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', ['phone' => '0500000000']);
        }
        $this->postJson('/api/v1/auth/login', ['phone' => '0500000000'])->assertStatus(429);
    }

    // ---------------------------------------------------------------- data exposure

    private function placedOrder(Customer $c): Order
    {
        Sanctum::actingAs($c);
        $num = $this->postJson('/api/v1/checkout', $this->cart(['payment_method' => 'cash']))->assertOk()->json('order_number');

        return Order::where('order_number', $num)->first();
    }

    public function test_order_status_hides_details_from_strangers(): void
    {
        $owner = Customer::create(['name' => 'Owner', 'phone' => '0500000001']);
        $order = $this->placedOrder($owner);
        $path = '/api/v1/orders/' . urlencode($order->order_number) . '/status';

        app('auth')->forgetGuards();
        $this->getJson($path)->assertOk()->assertJsonMissingPath('order')->assertJsonMissingPath('receipt_url');

        Sanctum::actingAs(Customer::create(['name' => 'Other', 'phone' => '0500000002']));
        $this->getJson($path)->assertJsonMissingPath('order');

        Sanctum::actingAs($owner);
        $this->getJson($path)->assertJsonPath('order.id', $order->id)->assertJsonStructure(['receipt_url']);
    }

    public function test_public_receipt_requires_signed_link(): void
    {
        $order = $this->placedOrder(Customer::create(['name' => 'A', 'phone' => '0500000003']));
        $this->get('/receipt/' . urlencode($order->order_number))->assertStatus(403);
        $this->get('/receipt/' . $order->id)->assertStatus(403);
        $this->get(URL::signedRoute('public.receipt', ['order_number' => ltrim($order->order_number, '#')]))->assertOk();
    }

    public function test_broadcast_payload_has_no_customer_data(): void
    {
        $order = $this->placedOrder(Customer::create(['name' => 'A', 'phone' => '0500000004']));
        $payload = (new OrderCreated($order))->broadcastWith();
        $this->assertSame(['id', 'order_number', 'status', 'order_type', 'payment_status'], array_keys($payload['order']));
    }

    // ---------------------------------------------------------------- staff access

    public function test_manager_portal_requires_manager_role(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $boss = User::create(['name' => 'Boss', 'email' => 'boss@n8.test', 'password' => Hash::make('x')]);
        $boss->assignRole('Super Admin');
        $noRole = User::create(['name' => 'Staff', 'email' => 'staff@n8.test', 'password' => Hash::make('x')]);

        $this->actingAs($noRole)->get('/manager')->assertStatus(403);
        $this->assertFalse($noRole->canAccessPanel(\Filament\Facades\Filament::getDefaultPanel()));
        $this->assertTrue($boss->isManager());
    }

    public function test_bootstrap_access_until_first_admin_assigned(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@n8.test', 'password' => Hash::make('x')]);
        $this->assertTrue($owner->isManager(), 'no manager exists yet: owner not locked out');

        $this->artisan('staff:make-admin', ['email' => 'owner@n8.test'])->assertSuccessful();
        $other = User::create(['name' => 'Other', 'email' => 'other@n8.test', 'password' => Hash::make('x')]);
        $this->assertFalse($other->isManager());
    }

    // ---------------------------------------------------------------- coupons / loyalty / orders

    public function test_coupon_is_applied_on_server_in_both_checkouts(): void
    {
        Offer::create(['title_ar' => 'خصم', 'coupon_code' => 'N8OFF20', 'discount_type' => 'percentage', 'discount_value' => 20, 'is_active' => true]);
        Sanctum::actingAs(Customer::create(['name' => 'A', 'phone' => '0500000005']));

        $cash = $this->postJson('/api/v1/checkout', $this->cart(['payment_method' => 'cash', 'coupon_code' => 'n8off20']))->assertOk();
        $o = Order::where('order_number', $cash->json('order_number'))->first();
        $this->assertEquals(32.0, (float) $o->grand_total); // 40 - 20%
        $this->assertSame('N8OFF20', $o->coupon_code);

        $online = $this->postJson('/api/v1/payments/checkout', $this->cart(['session_id' => 's2', 'coupon_code' => 'N8OFF20']))->assertOk();
        $this->assertEquals(32.0, (float) Order::where('order_number', $online->json('order_number'))->value('grand_total'));
    }

    public function test_expired_or_unknown_coupon_is_rejected(): void
    {
        Offer::create(['title_ar' => 'قديم', 'coupon_code' => 'OLD', 'discount_type' => 'fixed', 'discount_value' => 5, 'is_active' => true, 'expires_at' => now()->subDay()]);
        Sanctum::actingAs(Customer::create(['name' => 'A', 'phone' => '0500000006']));

        $this->postJson('/api/v1/coupons/validate', ['code' => 'OLD', 'subtotal' => 40])->assertStatus(422);
        $this->postJson('/api/v1/checkout', $this->cart(['payment_method' => 'cash', 'coupon_code' => 'SWEET10']))->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_cash_order_becomes_paid_when_delivered(): void
    {
        $order = $this->placedOrder(Customer::create(['name' => 'A', 'phone' => '0500000007']));
        $this->assertSame('pending', $order->payment_status);
        $order->update(['status' => 'delivered']);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_loyalty_counts_cups_and_reward_can_be_used_once(): void
    {
        $c = Customer::create(['name' => 'Loyal', 'phone' => '0500000008']);
        Sanctum::actingAs($c);
        foreach (range(1, 4) as $i) { // 4 orders x 2 cups = 8 cups
            $num = $this->postJson('/api/v1/checkout', $this->cart(['session_id' => "l$i", 'payment_method' => 'cash']))->json('order_number');
            Order::where('order_number', $num)->first()->update(['status' => 'delivered']);
        }

        $this->getJson('/api/v1/loyalty/status')->assertJson(['total_cups' => 8, 'rewards_available' => 1]);

        $num = $this->postJson('/api/v1/checkout', $this->cart(['session_id' => 'free', 'payment_method' => 'cash', 'redeem_loyalty' => true]))
            ->assertOk()->json('order_number');
        $free = Order::where('order_number', $num)->first();
        $this->assertEquals(20.0, (float) $free->loyalty_discount);
        $this->assertEquals(20.0, (float) $free->grand_total);

        $this->postJson('/api/v1/checkout', $this->cart(['session_id' => 'again', 'payment_method' => 'cash', 'redeem_loyalty' => true]))
            ->assertStatus(422);
        $this->assertSame(0, app(LoyaltyService::class)->status($c)['rewards_available']);
    }

    public function test_offline_checkout_does_not_default_to_branch_one(): void
    {
        Branch::query()->delete();
        $b = Branch::create(['name_ar' => 'ب', 'name_en' => 'B']);
        Sanctum::actingAs(Customer::create(['name' => 'A', 'phone' => '0500000012']));
        $num = $this->postJson('/api/v1/checkout', $this->cart(['payment_method' => 'cash']))->assertOk()->json('order_number');
        $this->assertSame($b->id, (int) Order::where('order_number', $num)->value('branch_id'));
    }
}
