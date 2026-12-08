<?php

use App\Authorization\PermissionCache;
use App\Enums\TenantType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Patient self-service.
 *
 * - patients.user_id links a patient record to the member account it belongs to (at most one
 *   record per account), so a member can check in, undo the check-in or cancel their own visits.
 * - Checking other people in becomes a doctor (and administrator) right: existing workspaces'
 *   system "receptionist" roles lose appointments.check-in, matching config/permissions.php.
 *   Their new appointments.self grant arrives with `permissions:sync` (new permissions are
 *   granted to the system roles that hold them by default).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('tenant_id')->constrained()->nullOnDelete();
            // Also the lookup index for "my visits" (WHERE user_id = ?)
            $table->unique('user_id');
        });

        $this->revokeReceptionistCheckIn();
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropUnique(['user_id']);
            $table->dropConstrainedForeignId('user_id');
        });
        // The revoked grant is not restored: `permissions:sync --roles` resets system roles if wanted
    }

    private function revokeReceptionistCheckIn(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'appointments.check-in')->value('id');

        if ($permissionId === null) {
            return; // Fresh database: roles are provisioned from config, which no longer grants it
        }

        $roles = DB::table('roles')
            ->join('tenants', 'tenants.id', '=', 'roles.tenant_id')
            ->where('tenants.type', TenantType::Doctor->value)
            ->where('roles.slug', 'receptionist')
            ->where('roles.is_system', true)
            ->select('roles.id', 'roles.tenant_id')
            ->get();

        if ($roles->isEmpty()) {
            return;
        }

        DB::table('permission_role')
            ->where('permission_id', $permissionId)
            ->whereIn('role_id', $roles->pluck('id'))
            ->delete();

        // Cached grants of those workspaces still list the permission
        $cache = app(PermissionCache::class);
        $roles->pluck('tenant_id')->unique()->each(fn ($tenantId) => $cache->flushTenant((int) $tenantId));
    }
};
