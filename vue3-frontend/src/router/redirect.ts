import type { Router } from 'vue-router'
import type { PermissionCheck } from '../stores/access'
import type { TenantType } from '../types/models'

/**
 * Where to go after signing in or up, from `?redirect=`: only same-app relative paths (no open
 * redirect via ?redirect=https://evil or //evil), and only pages this account can open, so a guest
 * sent from the clinic preview who signs in with a shop account lands home, not on "Forbidden".
 */
export function safeRedirect(
  router: Router,
  value: unknown,
  tenantType: TenantType,
  can: (check?: PermissionCheck) => boolean
): string | null {
  if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//')) return null
  const target = router.resolve(value)
  if (target.name === 'not-found') return null
  if (target.meta.tenant && target.meta.tenant !== tenantType) return null
  if (target.meta.storefront && tenantType !== 'marketplace') return null
  if (target.meta.permission !== undefined && !can(target.meta.permission)) return null
  return value
}
