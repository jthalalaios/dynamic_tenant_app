<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The storefront: a server-side cart per customer and the orders they place from it.
 *
 * - cart_items: one line per (customer, product). Nothing is reserved: stock is checked and
 *   taken when the cart is checked out (OrderService::place).
 * - orders.customer_id: the account an order was bought by (cart checkout), as opposed to
 *   placed_by, the staff member or customer who entered it. "My orders" reads it.
 * - The seeded "Sales floor" demo room of the shop is removed (only the seeded one: created by
 *   nobody), with its messages, mutes and read markers (cascading foreign keys).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();

            // One line per product; also the index of "this customer's cart"
            $table->unique(['user_id', 'product_id']);
            // ON DELETE CASCADE from products and tenants without scanning the table
            $table->index('product_id');
            $table->index('tenant_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('placed_by')->constrained('users')->nullOnDelete();
            // "My orders" newest first, and ON DELETE SET NULL when an account is deleted
            $table->index(['customer_id', 'id'], 'orders_customer_id_index');
        });

        DB::table('chat_rooms')
            ->where('slug', 'sales-floor')
            ->whereNull('created_by')
            ->whereIn('tenant_id', DB::table('tenants')->where('type', 'marketplace')->select('id'))
            ->delete();
    }

    public function down(): void
    {
        // The removed demo room is not restored
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_customer_id_index');
            $table->dropConstrainedForeignId('customer_id');
        });

        Schema::dropIfExists('cart_items');
    }
};
