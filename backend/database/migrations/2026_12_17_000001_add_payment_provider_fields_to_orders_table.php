<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: no column or row is dropped. Historical Stripe orders keep
 * their data and get payment_provider=stripe + their session id copied
 * out of the notes column, so they stay verifiable and filterable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_provider', 20)->nullable()->after('payment_status')->index();
            $table->string('payment_reference', 120)->nullable()->after('payment_provider')->index(); // provider checkout/session id
            $table->text('payment_checkout_url')->nullable()->after('payment_reference');
            $table->string('payment_charge_id', 120)->nullable()->after('payment_checkout_url');
            $table->string('payment_currency', 3)->nullable()->after('payment_charge_id');
            $table->timestamp('paid_at')->nullable()->after('payment_currency');
            $table->string('refund_status', 20)->nullable()->after('paid_at'); // refunded, partially_refunded
            $table->string('payment_error', 40)->nullable()->after('refund_status'); // e.g. amount_mismatch
        });

        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->string('event_id', 120);
            $table->string('type', 60)->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['provider', 'event_id']); // replay / duplicate delivery protection
        });

        // Backfill historical Stripe orders.
        DB::table('orders')->where('payment_method', 'stripe')->whereNull('payment_provider')
            ->orderBy('id')->chunkById(500, function ($orders) {
                foreach ($orders as $o) {
                    preg_match('/cs_[A-Za-z0-9_]+/', (string) $o->notes, $m);
                    DB::table('orders')->where('id', $o->id)->update([
                        'payment_provider' => 'stripe',
                        'payment_reference' => $m[0] ?? null,
                        'payment_currency' => 'AED',
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_provider']);
            $table->dropIndex(['payment_reference']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'payment_provider', 'payment_reference', 'payment_checkout_url', 'payment_charge_id',
                'payment_currency', 'paid_at', 'refund_status', 'payment_error',
            ]);
        });
    }
};
