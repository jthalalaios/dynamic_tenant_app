import { defineStore } from 'pinia'
import { computed, ref, shallowRef } from 'vue'
import { permissionsApi, rolesApi, type RolePayload } from '../api'
import type { PermissionGroup, Role } from '../types/models'
import { useUsersStore } from './lists'

/** Roles change rarely; a list older than this is refreshed on next use */
const FRESH_FOR_MS = 60_000

/**
 * The workspace's roles (a handful, so the API returns them all, unpaginated) and the permission
 * catalogue, shared by the Roles page and the Team page's role filter and role picker.
 * Concurrent loads share one request.
 */
export const useRolesStore = defineStore('roles', () => {
  const items = shallowRef<Role[]>([])
  const permissionGroups = shallowRef<PermissionGroup[]>([])
  const loading = ref(false)
  const loadedAt = ref(0)
  let pending: Promise<void> | null = null
  let groupsPending: Promise<void> | null = null

  const loaded = computed(() => loadedAt.value > 0)
  const byId = computed(() => new Map(items.value.map((role) => [role.id, role])))

  function refresh(): Promise<void> {
    pending ??= (async () => {
      loading.value = true
      try {
        items.value = await rolesApi.all()
        loadedAt.value = Date.now()
      } finally {
        loading.value = false
        pending = null
      }
    })()
    return pending
  }

  function ensure(): Promise<void> {
    return loaded.value && Date.now() - loadedAt.value < FRESH_FOR_MS ? Promise.resolve() : refresh()
  }

  /** The permission catalogue is defined in code on the API: once per session is enough */
  function ensurePermissionGroups(): Promise<void> {
    if (permissionGroups.value.length) return Promise.resolve()
    groupsPending ??= permissionsApi
      .grouped()
      .then((groups) => {
        permissionGroups.value = groups
      })
      .finally(() => {
        groupsPending = null
      })
    return groupsPending
  }

  /** Members' rows show their role names: they are stale after any role change */
  async function afterChange(): Promise<void> {
    useUsersStore().invalidate()
    await refresh()
  }

  async function create(payload: RolePayload): Promise<Role> {
    const role = await rolesApi.create(payload)
    await afterChange()
    return role
  }

  async function update(id: number, payload: Partial<RolePayload>): Promise<Role> {
    const role = await rolesApi.update(id, payload)
    await afterChange()
    return role
  }

  async function remove(id: number): Promise<void> {
    await rolesApi.remove(id)
    await afterChange()
  }

  function reset(): void {
    items.value = []
    permissionGroups.value = []
    loading.value = false
    loadedAt.value = 0
  }

  return { items, permissionGroups, loading, loaded, byId, ensure, refresh, ensurePermissionGroups, create, update, remove, reset }
})
