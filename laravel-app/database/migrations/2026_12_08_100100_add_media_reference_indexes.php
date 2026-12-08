<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes on the columns that reference media.id.
 *
 * PostgreSQL does not index foreign keys by itself. Without these, every media delete (the
 * ON DELETE SET NULL check) and every "is this image still used?" probe of the pruner would
 * scan all users / products: 200k+ rows per probe.
 *
 * Built CONCURRENTLY on PostgreSQL so applying this to a live database never blocks sign-ups or
 * logins; that cannot run inside a transaction, hence $withinTransaction.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'users_avatar_media_id_index' => ['users', 'avatar_media_id'],
        'products_image_media_id_index' => ['products', 'image_media_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => [$table, $column]) {
            if (DB::getDriverName() !== 'pgsql') {
                Schema::table($table, fn ($blueprint) => $blueprint->index($column, $name));

                continue;
            }

            // A failed CONCURRENTLY build leaves an INVALID index behind; drop it so a retry rebuilds it
            $invalid = DB::selectOne(
                'SELECT 1 FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ? AND NOT i.indisvalid',
                [$name],
            );

            if ($invalid) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
            }

            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$name} ON {$table} ({$column})");
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => [$table]) {
            if (DB::getDriverName() !== 'pgsql') {
                Schema::table($table, fn ($blueprint) => $blueprint->dropIndex($name));

                continue;
            }

            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }
};
