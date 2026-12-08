import { http, resource, upload, type UploadOptions } from '../http'
import type { Resource } from '../../types/api'
import type { PermissionGroup, Role, TeamMember } from '../../types/models'

export interface TeamMemberPayload {
  name: string
  email: string
  password?: string | null
  timezone?: string | null
  locale?: string | null
  currency?: string | null
  is_active?: boolean
  role_ids: number[]
}

export interface RolePayload {
  name: string
  description?: string | null
  is_admin?: boolean
  permissions: string[]
}

export const usersApi = {
  ...resource<TeamMember, TeamMemberPayload>('/admin/users'),
  /** A member's picture (needs users.update) */
  uploadAvatar: (id: number, file: Blob, options?: UploadOptions) =>
    upload<Resource<TeamMember>>(`/admin/users/${id}/avatar`, 'image', file, options).then((r) => r.data),
  removeAvatar: (id: number) => http.delete<Resource<TeamMember>>(`/admin/users/${id}/avatar`).then((r) => r.data)
}

export const rolesApi = {
  ...resource<Role, RolePayload>('/admin/roles'),
  /** Roles are few per tenant, so the endpoint is not paginated */
  all: () => http.get<{ data: Role[] }>('/admin/roles').then((r) => r.data)
}

export const permissionsApi = {
  grouped: () => http.get<{ data: PermissionGroup[] }>('/admin/permissions').then((r) => r.data)
}
