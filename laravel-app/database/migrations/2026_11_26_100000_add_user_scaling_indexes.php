<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for workspaces with 100k+ members.
 *
 * - (tenant_id, name, id): every user list is tenant scoped and sorted by name with the id
 *   as tie-breaker, so offset pages, keyset (cursor) pages and the ORDER BY all read the
 *   index in order instead of sorting the tenant's rows.
 * - pg_trgm GIN on name / email: the "contains" search (ILIKE '%term%') cannot use a
 *   btree; trigrams make it an index lookup.
 *
 * PostgreSQL builds them CONCURRENTLY, so applying this to a live database never blocks
 * sign-ups or logins. That cannot run inside a transaction, hence $withinTransaction.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('users', fn ($table) => $table->index(['tenant_id', 'name', 'id'], 'users_tenant_name_id_index'));

            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        // A failed CONCURRENTLY build leaves an INVALID index behind; drop it so a retry rebuilds it
        foreach (['users_tenant_name_id_index', 'users_name_trgm_index', 'users_email_trgm_index'] as $index) {
            $invalid = DB::selectOne(
                'SELECT 1 FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ? AND NOT i.indisvalid',
                [$index],
            );

            if ($invalid) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
            }
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS users_tenant_name_id_index ON users (tenant_id, name, id)');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS users_name_trgm_index ON users USING gin (name gin_trgm_ops)');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS users_email_trgm_index ON users USING gin (email gin_trgm_ops)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('users', fn ($table) => $table->dropIndex('users_tenant_name_id_index'));

            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS users_email_trgm_index');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS users_name_trgm_index');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS users_tenant_name_id_index');
        // pg_trgm is left installed: other objects may depend on it
    }
};
