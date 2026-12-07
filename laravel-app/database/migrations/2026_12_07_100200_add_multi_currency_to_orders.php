<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders can be placed in any supported currency. Each one also keeps its total in the
 * base currency (EUR) and the rate used, so revenue reports add up across currencies and
 * stay correct when rates move later.
 *
 * Existing orders in the base currency are backfilled exactly (rate 1). Older orders in
 * another currency keep null base amounts: converting them at today's rate would be wrong,
 * so reports leave them out rather than guess.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->char('base_currency', 3)->default('EUR')->after('currency');
            $table->unsignedBigInteger('base_total_cents')->nullable()->after('base_currency');
            // Units of `currency` per 1 `base_currency` when the order was placed
            $table->decimal('exchange_rate', 24, 12)->nullable()->after('base_total_cents');
            $table->timestamp('paid_at')->nullable()->after('placed_by');
        });

        Schema::table('order_items', function (Blueprint $table) {
            // Product currency and price before conversion into the order's currency
            $table->char('source_currency', 3)->nullable()->after('product_name');
            $table->unsignedBigInteger('source_unit_price_cents')->nullable()->after('source_currency');
            $table->unsignedBigInteger('base_line_total_cents')->nullable()->after('line_total_cents');
        });

        $base = config('currency.base', 'EUR');

        DB::table('orders')->where('currency', $base)->update([
            'base_total_cents' => DB::raw('total_cents'),
            'exchange_rate' => 1,
        ]);

        DB::table('order_items')
            ->whereIn('order_id', DB::table('orders')->select('id')->where('currency', $base))
            ->update([
                'base_line_total_cents' => DB::raw('line_total_cents'),
                'source_currency' => $base,
                'source_unit_price_cents' => DB::raw('unit_price_cents'),
            ]);

        // Paid-like orders get their best known payment time
        DB::table('orders')->whereIn('status', ['paid', 'shipped', 'delivered'])->update(['paid_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn(['source_currency', 'source_unit_price_cents', 'base_line_total_cents']));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['base_currency', 'base_total_cents', 'exchange_rate', 'paid_at']));
    }
};
