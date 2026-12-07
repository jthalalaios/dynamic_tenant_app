<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * One row per checkout attempt for a payable (order, appointment). Amounts are minor
         * units of the charged currency, plus the base currency (EUR) equivalent and the rate
         * used, frozen at checkout time.
         */
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            // Public identifier (URLs, provider metadata) and the provider idempotency key
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('payable_type', 32);
            $table->unsignedBigInteger('payable_id');
            $table->string('provider', 32);
            // Checkout session id, and the provider's payment id once paid (Stripe PaymentIntent)
            $table->string('provider_reference')->nullable();
            $table->string('provider_payment_id')->nullable();
            $table->string('status', 32)->default('pending');
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3);
            $table->unsignedBigInteger('base_amount_cents');
            $table->char('base_currency', 3);
            // Units of `currency` per 1 unit of the payable's own currency
            $table->decimal('exchange_rate', 24, 12)->default(1);
            $table->text('checkout_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->string('failure_message')->nullable();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Webhook lookups
            $table->unique(['provider', 'provider_reference']);
            $table->index(['provider', 'provider_payment_id']);
            // "Open checkout for this order?" and the payable's payment history
            $table->index(['payable_type', 'payable_id', 'status']);
            // Revenue reports: succeeded payments of a workspace over a period
            $table->index(['tenant_id', 'status', 'paid_at']);
        });

        // A payable can be paid once: a second success is flagged for refund instead
        DB::statement("CREATE UNIQUE INDEX payments_one_success_per_payable ON payments (payable_type, payable_id) WHERE status = 'succeeded'");

        // Provider events already applied, so redelivered webhooks are acknowledged without effect
        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->string('event_id');
            $table->string('type', 96);
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('processed_at');

            $table->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payments');
    }
};
