<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the shop, matching the queries it runs:
 *
 * - order_items (order_id): every order page counts and loads its lines by order. PostgreSQL does
 *   not index foreign keys itself, so this was a scan of every line ever sold, per page.
 * - order_items (product_id), orders (placed_by): ON DELETE SET NULL targets.
 * - orders (tenant_id, created_at) and (tenant_id, status, created_at): the order list and its
 *   status filter, newest first, read in index order. The second replaces (tenant_id, status).
 * - products (tenant_id, name) and (tenant_id, is_active, name): the staff product list and the
 *   public catalogue (active products only), both sorted by name.
 * - pg_trgm GIN on orders number / customer_name and products name / sku: the "contains"
 *   searches (ILIKE '%term%') become index lookups.
 *
 * PostgreSQL builds them CONCURRENTLY so a live shop keeps working; that cannot run inside a
 * transaction, hence $withinTransaction.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** name => [table, btree columns] */
    private const BTREE = [
        'order_items_order_id_index' => ['order_items', ['order_id']],
        'order_items_product_id_index' => ['order_items', ['product_id']],
        'orders_placed_by_index' => ['orders', ['placed_by']],
        'orders_tenant_created_index' => ['orders', ['tenant_id', 'created_at']],
        'orders_tenant_status_created_index' => ['orders', ['tenant_id', 'status', 'created_at']],
        'products_tenant_name_index' => ['products', ['tenant_id', 'name']],
        'products_tenant_active_name_index' => ['products', ['tenant_id', 'is_active', 'name']],
    ];

    /** name => [table, column] (PostgreSQL only) */
    private const TRIGRAM = [
        'orders_number_trgm_index' => ['orders', 'number'],
        'orders_customer_name_trgm_index' => ['orders', 'customer_name'],
        'products_name_trgm_index' => ['products', 'name'],
        'products_sku_trgm_index' => ['products', 'sku'],
    ];

    /** Superseded by the wider indexes above: [table, name] */
    private const REPLACED = [
        ['orders', 'orders_tenant_id_status_index'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            foreach (self::BTREE as $name => [$table, $columns]) {
                Schema::table($table, fn ($t) => $t->index($columns, $name));
            }

            foreach (self::REPLACED as [$table, $name]) {
                Schema::table($table, fn ($t) => $t->dropIndex($name));
            }

            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        // A failed CONCURRENTLY build leaves an INVALID index behind; drop it so a retry rebuilds it
        foreach ([...array_keys(self::BTREE), ...array_keys(self::TRIGRAM)] as $index) {
            $invalid = DB::selectOne(
                'SELECT 1 FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ? AND NOT i.indisvalid',
                [$index],
            );

            if ($invalid) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
            }
        }

        foreach (self::BTREE as $name => [$table, $columns]) {
            DB::statement(sprintf('CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON %s (%s)', $name, $table, implode(', ', $columns)));
        }

        foreach (self::TRIGRAM as $name => [$table, $column]) {
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$name} ON {$table} USING gin ({$column} gin_trgm_ops)");
        }

        foreach (self::REPLACED as [, $name]) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('orders', fn ($t) => $t->index(['tenant_id', 'status'], 'orders_tenant_id_status_index'));

            foreach (self::BTREE as $name => [$table]) {
                Schema::table($table, fn ($t) => $t->dropIndex($name));
            }

            return;
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS orders_tenant_id_status_index ON orders (tenant_id, status)');

        foreach ([...array_keys(self::TRIGRAM), ...array_keys(self::BTREE)] as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
        // pg_trgm is left installed: other objects may depend on it
    }
};
