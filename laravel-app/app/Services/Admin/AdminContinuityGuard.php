<?php

namespace App\Services\Admin;

use App\Exceptions\BusinessRuleException;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Keeps at least one active administrator in a tenant.
 *
 * Every change that can take administrator rights away (a member's roles, deactivation,
 * deletion, an admin role losing its flag or being deleted) calls this inside its transaction.
 * It first locks the tenant's row, so such changes run one at a time per tenant, then counts the
 * administrators left. Locking the administrators' own rows would not be enough: two admins
 * demoting each other lock different rows, both see the other one, and both commit. A plain
 * count also works on PostgreSQL, which refuses `count(*) ... FOR UPDATE` outright.
 *
 * Under READ COMMITTED each statement sees what committed before it started, so the count that
 * follows the lock sees whatever the previous holder of the lock changed.
 */
class AdminContinuityGuard
{
    /**
     * Refuse when, once `$user` stops being an administrator, no other active one remains.
     *
     * @param  list<int>|null  $nextRoleIds  the member's roles after the change; null = removed / deactivated
     */
    public function ensureAfterMemberChange(User $user, ?array $nextRoleIds): void
    {
        $this->lockTenant($user->tenant_id);

        $adminRoleIds = $this->adminRoleIds($user->tenant_id);
        $isAdminNow = $user->roles()->whereIn('roles.id', $adminRoleIds)->exists();
        $staysAdmin = $nextRoleIds !== null && array_intersect($adminRoleIds, $nextRoleIds) !== [];

        if (! $isAdminNow || $staysAdmin) {
            return;
        }

        $this->ensureRemaining($user->tenant_id, $adminRoleIds, exceptUserId: $user->getKey());
    }

    /**
     * Refuse when, once `$role` no longer grants administration (flag cleared or role deleted),
     * no active member is an administrator through another role.
     */
    public function ensureAfterRoleChange(Role $role): void
    {
        if (! $role->getOriginal('is_admin')) {
            return;
        }

        $this->lockTenant($role->tenant_id);

        $otherAdminRoles = array_values(array_diff($this->adminRoleIds($role->tenant_id), [$role->getKey()]));

        $this->ensureRemaining($role->tenant_id, $otherAdminRoles);
    }

    private function lockTenant(int $tenantId): void
    {
        DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->value('id');
    }

    /**
     * @return list<int>
     */
    private function adminRoleIds(int $tenantId): array
    {
        return Role::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_admin', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $adminRoleIds
     */
    private function ensureRemaining(int $tenantId, array $adminRoleIds, ?int $exceptUserId = null): void
    {
        $remaining = $adminRoleIds !== [] && User::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->when($exceptUserId !== null, fn ($query) => $query->whereKeyNot($exceptUserId))
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('roles.id', $adminRoleIds))
            ->exists();

        if (! $remaining) {
            throw new BusinessRuleException(__('messages.last_admin'), 'last_admin', 422);
        }
    }
}
