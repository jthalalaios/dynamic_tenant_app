<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for large clinics (the doctor workspace), matching the queries it runs:
 *
 * - patients (tenant_id, last_name, first_name, id): the patient list is tenant scoped and sorted
 *   by name with the id as tie-breaker, so pages are read in index order (no sort). Replaces the
 *   narrower (tenant_id, last_name) index.
 * - pg_trgm GIN on patients first_name / last_name / email / phone: the "contains" search
 *   (ILIKE '%term%' across those columns) becomes a bitmap index lookup instead of a scan.
 * - appointments (tenant_id, status, scheduled_at): the status filter of the appointment list,
 *   in date order. Replaces (tenant_id, status).
 * - appointments (patient_id, scheduled_at): a patient's visits ("my visits", the patient filter)
 *   and the cascade when a patient is deleted.
 * - appointments doctor_id / checked_in_by: PostgreSQL does not index foreign keys itself; without
 *   these, deleting a user scans every appointment to apply ON DELETE SET NULL.
 *
 * PostgreSQL builds them CONCURRENTLY so a live clinic keeps working; that cannot run inside a
 * transaction, hence $withinTransaction.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** name => [table, btree columns] */
    private const BTREE = [
        'patients_tenant_name_id_index' => ['patients', ['tenant_id', 'last_name', 'first_name', 'id']],
        'appointments_tenant_status_scheduled_index' => ['appointments', ['tenant_id', 'status', 'scheduled_at']],
        'appointments_patient_scheduled_index' => ['appointments', ['patient_id', 'scheduled_at']],
        'appointments_doctor_id_index' => ['appointments', ['doctor_id']],
        'appointments_checked_in_by_index' => ['appointments', ['checked_in_by']],
    ];

    /** name => [table, column] (PostgreSQL only) */
    private const TRIGRAM = [
        'patients_first_name_trgm_index' => ['patients', 'first_name'],
        'patients_last_name_trgm_index' => ['patients', 'last_name'],
        'patients_email_trgm_index' => ['patients', 'email'],
        'patients_phone_trgm_index' => ['patients', 'phone'],
    ];

    /** Superseded by the wider indexes above: [table, name] */
    private const REPLACED = [
        ['patients', 'patients_tenant_id_last_name_index'],
        ['appointments', 'appointments_tenant_id_status_index'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            foreach (self::BTREE as $name => [$table, $columns]) {
                Schema::table($table, fn ($t) => $t->index($columns, $name));
            }

            // Dropped after the replacements exist, so a foreign key never loses its index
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
            Schema::table('patients', fn ($t) => $t->index(['tenant_id', 'last_name'], 'patients_tenant_id_last_name_index'));
            Schema::table('appointments', fn ($t) => $t->index(['tenant_id', 'status'], 'appointments_tenant_id_status_index'));

            foreach (self::BTREE as $name => [$table]) {
                Schema::table($table, fn ($t) => $t->dropIndex($name));
            }

            return;
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS patients_tenant_id_last_name_index ON patients (tenant_id, last_name)');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS appointments_tenant_id_status_index ON appointments (tenant_id, status)');

        foreach ([...array_keys(self::TRIGRAM), ...array_keys(self::BTREE)] as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
        // pg_trgm is left installed: other objects may depend on it
    }
};
