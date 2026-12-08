<template>
  <main class="page">
    <PageHeader :eyebrow="t('nav.administration')" :title="t('admin.users.title')" :subtitle="t('admin.users.subtitle')">
      <template #actions>
        <Button v-if="$can('users.create')" :label="t('admin.users.new')" icon="pi pi-user-plus" @click="openCreate" />
      </template>
    </PageHeader>

    <BaseCard>
      <div class="table-toolbar">
        <div class="table-toolbar__filters">
          <IconField>
            <InputIcon class="pi pi-search" />
            <InputText v-model="users.filters.search" :placeholder="t('admin.users.search')" :aria-label="t('admin.users.search')" maxlength="100" @input="table.applyDebounced" />
          </IconField>
          <Select v-model="users.filters.role_id" :options="roles.items" optionLabel="name" optionValue="id" showClear :placeholder="t('admin.users.anyRole')" @change="table.apply" />
        </div>
      </div>

      <DataTable v-bind="table.bindings.value" stripedRows @page="table.onPage">
        <template #empty>{{ t('common.noResults') }}</template>
        <Column :header="t('auth.name')">
          <template #body="{ data }">
            <div class="user-cell">
              <UserAvatar :user="data" size="md" />
              <div class="user-cell__text">
                <strong>{{ data.name }}</strong>
                <span class="muted">{{ data.email }}</span>
              </div>
            </div>
          </template>
        </Column>
        <Column :header="t('nav.roles')">
          <template #body="{ data }">
            <div class="tag-list">
              <Tag v-for="role in data.roles" :key="role.id" :value="role.name" :severity="role.is_admin ? 'contrast' : 'secondary'" rounded />
            </div>
          </template>
        </Column>
        <Column :header="t('common.status')">
          <template #body="{ data }">
            <Tag :value="data.is_active ? t('common.active') : t('common.inactive')" :severity="data.is_active ? 'success' : 'danger'" rounded />
          </template>
        </Column>
        <Column :header="t('admin.users.lastLogin')">
          <template #body="{ data }">{{ fmt.dateTime(data.last_login_at) }}</template>
        </Column>
        <Column :header="t('common.actions')" headerClass="row-actions">
          <template #body="{ data }">
            <div class="row-actions">
              <Button v-if="$can('users.update')" icon="pi pi-pencil" text rounded size="small" :aria-label="t('common.edit')" @click="openEdit(data)" />
              <Button
                v-if="$can('users.delete') && data.id !== user.user?.id"
                icon="pi pi-trash"
                text
                rounded
                size="small"
                severity="danger"
                :aria-label="t('common.delete')"
                @click="confirmDelete(data)"
              />
            </div>
          </template>
        </Column>
      </DataTable>
    </BaseCard>

    <Dialog v-model:visible="dialogOpen" modal :header="editing ? t('admin.users.edit') : t('admin.users.new')" :style="{ width: 'min(640px, 95vw)' }">
      <form id="user-form" class="dialog-form" @submit.prevent="save" novalidate>
        <div class="field field--full">
          <label>{{ t('admin.users.picture') }}</label>
          <!-- Existing member: stored at once. New member: held until the member exists -->
          <ImageUploader
            v-if="$can('users.update')"
            :key="editing?.id ?? 'new'"
            :current="editing?.avatar ?? null"
            collection="avatar"
            previewVariant="md"
            :upload="editing ? uploadAvatar : undefined"
            :remove="editing ? removeAvatar : undefined"
            v-model:pending="pendingAvatar"
          />
          <small v-else class="muted">{{ t('admin.users.pictureNeedsUpdate') }}</small>
        </div>
        <div class="field">
          <label for="u_name">{{ t('auth.name') }}</label>
          <InputText id="u_name" v-model="form.name" :invalid="!!errors.first('name')" fluid />
          <small v-if="errors.first('name')" class="field-error">{{ errors.first('name') }}</small>
        </div>
        <div class="field">
          <label for="u_email">{{ t('auth.email') }}</label>
          <InputText id="u_email" v-model="form.email" type="email" :invalid="!!errors.first('email')" fluid />
          <small v-if="errors.first('email')" class="field-error">{{ errors.first('email') }}</small>
        </div>
        <div class="field field--full">
          <label for="u_password">{{ editing ? t('admin.users.newPasswordOptional') : t('auth.password') }}</label>
          <Password inputId="u_password" v-model="form.password" toggleMask autocomplete="new-password" :invalid="!!errors.first('password')" fluid />
          <small v-if="errors.first('password')" class="field-error">{{ errors.first('password') }}</small>
        </div>
        <div class="field field--full">
          <label for="u_roles">{{ t('nav.roles') }}</label>
          <MultiSelect inputId="u_roles" v-model="form.role_ids" :options="roles.items" optionLabel="name" optionValue="id" display="chip" :invalid="!!roleError" fluid />
          <small v-if="roleError" class="field-error">{{ roleError }}</small>
          <small class="muted">{{ t('admin.users.rolesHint') }}</small>
        </div>
        <div v-if="editing" class="field field--full toggle-field">
          <ToggleSwitch inputId="u_active" v-model="form.is_active" :disabled="editing.id === user.user?.id" />
          <label for="u_active">{{ t('common.active') }}</label>
        </div>
      </form>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="dialogOpen = false" />
        <Button :label="t('common.save')" type="submit" form="user-form" :loading="saving" />
      </template>
    </Dialog>
  </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useConfirm } from 'primevue/useconfirm'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import InputText from 'primevue/inputtext'
import MultiSelect from 'primevue/multiselect'
import Password from 'primevue/password'
import Select from 'primevue/select'
import Tag from 'primevue/tag'
import ToggleSwitch from 'primevue/toggleswitch'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import PageHeader from '../../components/shared/PageHeader.vue'
import ImageUploader from '../../components/shared/ImageUploader.vue'
import UserAvatar from '../../components/shared/UserAvatar.vue'
import { ApiError, usersApi, type UploadOptions } from '../../api'
import { useAuthStore, useRolesStore, useUserStore, useUsersStore } from '../../stores'
import { useListTable } from '../../composables/useListTable'
import { useNotify } from '../../composables/useNotify'
import { useFormErrors } from '../../composables/useFormErrors'
import { useFormatters } from '../../composables/useFormatters'
import type { TeamMember } from '../../types/models'

const { t } = useI18n()
const confirm = useConfirm()
const notify = useNotify()
const errors = useFormErrors()
const fmt = useFormatters()
const auth = useAuthStore()
const user = useUserStore()
const users = useUsersStore()
const roles = useRolesStore()
const table = useListTable(users)

const dialogOpen = ref(false)
const saving = ref(false)
const editing = ref<TeamMember | null>(null)
const emptyForm = () => ({ name: '', email: '', password: '', role_ids: [] as number[], is_active: true })
const form = reactive(emptyForm())
/** Picture chosen for a member who does not exist yet: uploaded right after creating them */
const pendingAvatar = ref<File | null>(null)
const roleError = computed(() => errors.first('role_ids') ?? Object.entries(errors.errors.value).find(([k]) => k.startsWith('role_ids.'))?.[1]?.[0])

function openCreate() {
  editing.value = null
  pendingAvatar.value = null
  errors.clear()
  Object.assign(form, emptyForm())
  dialogOpen.value = true
}

/** Show a member's new state in the open dialog and in the table, without reloading the page */
async function applyMember(member: TeamMember) {
  if (editing.value?.id === member.id) editing.value = member
  users.upsert(member)
  // Your own picture is also in the navbar
  if (member.id === user.user?.id) await auth.refreshSession()
}

async function uploadAvatar(file: File, options: UploadOptions) {
  if (!editing.value) return
  await applyMember(await usersApi.uploadAvatar(editing.value.id, file, options))
  notify.success(t('uploads.saved'))
}

async function removeAvatar() {
  if (!editing.value) return
  await applyMember(await usersApi.removeAvatar(editing.value.id))
  notify.success(t('uploads.removed'))
}

function openEdit(member: TeamMember) {
  editing.value = member
  errors.clear()
  Object.assign(form, {
    name: member.name,
    email: member.email,
    password: '',
    role_ids: member.roles?.map((r) => r.id) ?? [],
    is_active: member.is_active
  })
  dialogOpen.value = true
}

async function save() {
  saving.value = true
  errors.clear()
  try {
    if (editing.value) {
      await users.update(editing.value.id, {
        name: form.name,
        email: form.email,
        password: form.password || null,
        role_ids: form.role_ids,
        is_active: form.is_active
      })
      // Editing yourself may change your own permissions
      if (editing.value.id === user.user?.id) await auth.refreshSession()
    } else {
      const created = await users.create({ name: form.name, email: form.email, password: form.password, role_ids: form.role_ids })
      if (pendingAvatar.value) {
        // The member exists either way; a failed picture is reported, not fatal
        try {
          users.upsert(await usersApi.uploadAvatar(created.id, pendingAvatar.value))
        } catch (err) {
          const apiError = ApiError.from(err)
          notify.warn(t('uploads.savedWithoutPicture', { reason: apiError.firstError('image') ?? apiError.message }))
        }
        pendingAvatar.value = null
      }
    }
    notify.success(t('common.saved'))
    dialogOpen.value = false
  } catch (err) {
    if (!errors.capture(err)) notify.error(err)
  } finally {
    saving.value = false
  }
}

function confirmDelete(member: TeamMember) {
  confirm.require({
    header: t('common.confirmDeleteTitle'),
    message: t('admin.users.confirmDelete', { name: member.name }),
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: t('common.cancel'), text: true },
    acceptProps: { label: t('common.delete'), severity: 'danger' },
    accept: async () => {
      try {
        await users.remove(member.id)
        notify.success(t('common.deleted'))
      } catch (err) {
        notify.error(err)
      }
    }
  })
}

onMounted(() => {
  void table.load()
  roles.ensure().catch((err: unknown) => notify.error(err))
})
</script>

<style scoped>
.user-cell {
  display: flex;
  align-items: center;
  gap: 0.7rem;
}
.user-cell__text {
  display: grid;
  min-width: 0;
}
.tag-list {
  display: flex;
  flex-wrap: wrap;
  gap: 0.3rem;
}
.toggle-field {
  display: flex !important;
  align-items: center;
  gap: 0.6rem;
}
</style>
