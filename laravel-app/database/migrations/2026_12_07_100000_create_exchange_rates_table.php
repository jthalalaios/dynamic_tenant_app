<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Latest exchange rates, one row per base/quote pair (refreshed hourly by FetchExchangeRates).
 * `rate` = units of quote_currency per 1 base_currency, exact decimal (never a float).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('base_currency', 3);
            $table->char('quote_currency', 3);
            $table->decimal('rate', 24, 12);
            $table->string('provider', 32);
            // When the provider last updated the rate, and when this app fetched it
            $table->timestamp('rate_updated_at')->nullable();
            $table->timestamp('fetched_at');
            $table->timestamps();

            // Lookup key of every conversion and the upsert target of every refresh
            $table->unique(['base_currency', 'quote_currency']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
