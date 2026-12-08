<template>
  <main class="page">
    <PageHeader :eyebrow="t('nav.appointments')" :title="t('doctor.appointments.title')" :subtitle="t('doctor.appointments.subtitle')">
      <template #actions>
        <PresenceToggle v-if="$can('presence.toggle')" />
        <Button v-if="$can('appointments.create')" :label="t('doctor.appointments.new')" icon="pi pi-plus" @click="openCreate" />
      </template>
    </PageHeader>

    <BaseCard>
      <div class="table-toolbar">
        <div class="table-toolbar__filters">
          <DatePicker v-model="day" dateFormat="yy-mm-dd" showIcon showButtonBar :placeholder="t('doctor.appointments.anyDay')" />
          <Select v-model="appointments.filters.status" :options="statusOptions" optionLabel="label" optionValue="value" showClear :placeholder="t('doctor.appointments.anyStatus')" @change="table.apply" />
        </div>
      </div>

      <DataTable v-bind="table.bindings.value" stripedRows @page="table.onPage">
        <template #empty>{{ t('common.noResults') }}</template>
        <Column :header="t('doctor.appointments.when')">
          <template #body="{ data }">{{ fmt.dateTime(data.scheduled_at) }}</template>
        </Column>
        <Column :header="t('nav.patients')">
          <template #body="{ data }">{{ data.patient?.full_name }}</template>
        </Column>
        <Column :header="t('doctor.appointments.reason')">
          <template #body="{ data }">{{ t(`doctor.reasons.${snakeToCamel(data.reason)}`) }}</template>
        </Column>
        <Column :header="t('common.status')">
          <template #body="{ data }"><StatusTag kind="appointment" :status="data.status" /></template>
        </Column>
        <Column :header="t('doctor.appointments.fee')">
          <template #body="{ data }">
            <div v-if="data.fee_cents > 0" class="fee-cell">
              <MoneyAmount :cents="data.fee_cents" :currency="data.currency" />
              <StatusTag v-if="data.payment" kind="payment" :status="data.payment.status" />
              <Tag v-else-if="data.paid_at" :value="t('payments.status.succeeded')" severity="success" rounded />
            </div>
            <span v-else class="muted">{{ t('doctor.appointments.noFee') }}</span>
          </template>
        </Column>
        <Column :header="t('doctor.appointments.checkedInBy')">
          <template #body="{ data }">
            <span v-if="data.checked_in_by">{{ data.checked_in_by.name }} · {{ fmt.time(data.checked_in_at) }}</span>
            <span v-else class="muted">—</span>
          </template>
        </Column>
        <Column :header="t('common.actions')" headerClass="row-actions">
          <template #body="{ data }">
            <div class="row-actions">
              <!-- Check-in and its undo: offered only where the API allows this viewer (doctors: any visit; others: their own) -->
              <Button
                v-if="data.abilities.check_in"
                icon="pi pi-check"
                size="small"
                :label="t('cards.checkIn')"
                :disabled="!data.is_mine && !presence.online"
                :title="data.is_mine || presence.online ? undefined : t('presence.offlineBanner')"
                :loading="busyId === data.id"
                @click="checkIn(data)"
              />
              <Button
                v-if="data.abilities.undo_check_in"
                icon="pi pi-undo"
                size="small"
                severity="secondary"
                outlined
                :label="t('cards.undoCheckIn')"
                :disabled="!data.is_mine && !presence.online"
                :title="data.is_mine || presence.online ? undefined : t('presence.offlineBanner')"
                :loading="busyId === data.id"
                @click="undoCheckIn(data)"
              />
              <Button
                v-for="next in data.allowed_transitions.filter((s: AppointmentStatus) => s !== 'checked_in' && s !== 'scheduled')"
                v-show="$can('appointments.update')"
                :key="next"
                size="small"
                text
                :label="t(`doctor.appointments.to.${snakeToCamel(next)}`)"
                :loading="busyId === data.id"
                @click="setStatus(data, next)"
              />
              <Button
                v-if="$can('appointments.pay') && data.can_pay"
                icon="pi pi-credit-card"
                size="small"
                severity="contrast"
                outlined
                :label="t('payments.collectFee')"
                @click="openPay(data)"
              />
              <Button v-if="$can('appointments.update') && data.status === 'scheduled'" icon="pi pi-pencil" text rounded size="small" :aria-label="t('common.edit')" @click="openEdit(data)" />
              <Button v-if="$can('appointments.delete')" icon="pi pi-trash" text rounded size="small" severity="danger" :aria-label="t('common.delete')" @click="confirmDelete(data)" />
            </div>
          </template>
        </Column>
      </DataTable>
    </BaseCard>

    <Dialog v-model:visible="dialogOpen" modal :header="editing ? t('doctor.appointments.edit') : t('doctor.appointments.new')" :style="{ width: 'min(640px, 95vw)' }">
      <form id="appointment-form" class="dialog-form" @submit.prevent="save" novalidate>
        <div class="field field--full">
          <label for="patient">{{ t('nav.patients') }}</label>
          <AutoComplete
            inputId="patient"
            v-model="form.patient"
            :suggestions="patientSuggestions"
            optionLabel="full_name"
            forceSelection
            dropdown
            :invalid="!!errors.first('patient_id')"
            fluid
            @complete="searchPatients"
          />
          <small v-if="errors.first('patient_id')" class="field-error">{{ errors.first('patient_id') }}</small>
        </div>
        <div class="field">
          <label for="scheduled_at">{{ t('doctor.appointments.when') }} <span class="muted">({{ prefs.timezone }})</span></label>
          <DatePicker inputId="scheduled_at" v-model="form.scheduledAt" showTime hourFormat="24" :stepMinute="5" dateFormat="yy-mm-dd" :invalid="!!errors.first('scheduled_at')" fluid />
          <small v-if="errors.first('scheduled_at')" class="field-error">{{ errors.first('scheduled_at') }}</small>
        </div>
        <div class="field">
          <label for="duration">{{ t('doctor.appointments.duration') }}</label>
          <InputNumber inputId="duration" v-model="form.duration" :min="5" :max="480" :step="5" showButtons suffix=" min" fluid />
        </div>
        <div class="field field--full">
          <label for="reason">{{ t('doctor.appointments.reason') }}</label>
          <Select inputId="reason" v-model="form.reason" :options="reasonOptions" optionLabel="label" optionValue="value" :invalid="!!errors.first('reason')" fluid />
          <small v-if="errors.first('reason')" class="field-error">{{ errors.first('reason') }}</small>
        </div>
        <div class="field">
          <label for="fee">{{ t('doctor.appointments.fee') }}</label>
          <InputNumber
            :key="form.currency"
            inputId="fee"
            v-model="form.fee"
            mode="currency"
            :currency="form.currency"
            :locale="prefs.intl"
            :minFractionDigits="feeDecimals"
            :maxFractionDigits="feeDecimals"
            :min="0"
            :disabled="feeLocked"
            :invalid="!!errors.first('fee_cents')"
            fluid
          />
          <small v-if="errors.first('fee_cents')" class="field-error">{{ errors.first('fee_cents') }}</small>
          <small v-else-if="feeLocked" class="muted">{{ t('doctor.appointments.feeLocked') }}</small>
        </div>
        <div class="field">
          <label>{{ t('marketplace.products.currency') }}</label>
          <CurrencySelector v-model="form.currency" :disabled="feeLocked" />
        </div>
        <div class="field field--full">
          <label for="notes">{{ t('common.notes') }}</label>
          <Textarea id="notes" v-model="form.notes" rows="3" autoResize fluid />
        </div>
      </form>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="dialogOpen = false" />
        <Button :label="t('common.save')" type="submit" form="appointment-form" :loading="saving" />
      </template>
    </Dialog>

    <PaymentDialog
      v-if="paying"
      v-model:visible="payOpen"
      :description="t('doctor.appointments.payTitle', { name: paying.patient?.full_name ?? '', when: fmt.dateTime(paying.scheduled_at) })"
      :cents="paying.fee_cents"
      :currency="paying.currency"
      :loading="payLoading"
      @confirm="pay"
    />
  </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useConfirm } from 'primevue/useconfirm'
import AutoComplete, { type AutoCompleteCompleteEvent } from 'primevue/autocomplete'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import DatePicker from 'primevue/datepicker'
import Dialog from 'primevue/dialog'
import InputNumber from 'primevue/inputnumber'
import Select from 'primevue/select'
import Tag from 'primevue/tag'
import Textarea from 'primevue/textarea'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import PageHeader from '../../components/shared/PageHeader.vue'
import StatusTag from '../../components/shared/StatusTag.vue'
import PresenceToggle from './PresenceToggle.vue'
import MoneyAmount from '../../components/shared/MoneyAmount.vue'
import CurrencySelector from '../../components/shared/CurrencySelector.vue'
import PaymentDialog from '../../components/shared/PaymentDialog.vue'
import { usePayments } from '../../composables/usePayments'
import { currencyDecimals, fromMinor, toMinor } from '../../helpers/money'
import { ApiError, appointmentsApi, patientsApi } from '../../api'
import { useAppointmentsStore, usePreferencesStore, usePresenceStore, useUserStore } from '../../stores'
import { useListTable } from '../../composables/useListTable'
import { useNotify } from '../../composables/useNotify'
import { useFormErrors } from '../../composables/useFormErrors'
import { useFormatters } from '../../composables/useFormatters'
import { dateToIsoDay, dateToWallTime, wallTimeToDate } from '../../helpers/timezone'
import { snakeToCamel } from '../../helpers/text'
import type { Appointment, AppointmentReason, AppointmentStatus, Patient } from '../../types/models'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const confirm = useConfirm()
const notify = useNotify()
const errors = useFormErrors()
const fmt = useFormatters()
const prefs = usePreferencesStore()
const presence = usePresenceStore()
const user = useUserStore()

const STATUSES: AppointmentStatus[] = ['scheduled', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show']
const REASONS: AppointmentReason[] = ['consultation', 'follow_up', 'new_patient', 'exam']

const statusOptions = computed(() => STATUSES.map((s) => ({ value: s, label: t(`status.appointment.${snakeToCamel(s)}`) })))
const reasonOptions = computed(() => REASONS.map((r) => ({ value: r, label: t(`doctor.reasons.${snakeToCamel(r)}`) })))

// Defaults to "today" in the user's time zone (the store's default filter)
const appointments = useAppointmentsStore()
const table = useListTable(appointments)

/** The picker works on Dates, the filter (and the URL) on YYYY-MM-DD days; clearing = any day */
const day = computed<Date | null>({
  get: () => (appointments.filters.date ? wallTimeToDate(`${appointments.filters.date}T00:00`) : null),
  set: (value) => {
    appointments.filters.date = value ? dateToIsoDay(value) : ''
    void table.apply()
  }
})

const busyId = ref<number | null>(null)

async function act(appointment: Appointment, request: (id: number) => Promise<Appointment>, done: string) {
  busyId.value = appointment.id
  try {
    appointments.upsert(await request(appointment.id))
    notify.success(done)
  } catch (err) {
    if (err instanceof ApiError && err.code === 'user_offline') await presence.refresh().catch(() => {})
    notify.error(err)
  } finally {
    busyId.value = null
  }
}

function checkIn(appointment: Appointment) {
  return act(appointment, appointmentsApi.checkIn, t('doctor.dashboard.checkedInToast', { name: appointment.patient?.full_name ?? '' }))
}

function undoCheckIn(appointment: Appointment) {
  return act(appointment, appointmentsApi.undoCheckIn, t('doctor.dashboard.checkInUndoneToast', { name: appointment.patient?.full_name ?? '' }))
}

async function setStatus(appointment: Appointment, status: AppointmentStatus) {
  busyId.value = appointment.id
  try {
    appointments.upsert(await appointmentsApi.setStatus(appointment.id, status))
  } catch (err) {
    notify.error(err)
  } finally {
    busyId.value = null
  }
}

function confirmDelete(appointment: Appointment) {
  confirm.require({
    header: t('common.confirmDeleteTitle'),
    message: t('doctor.appointments.confirmDelete', { name: appointment.patient?.full_name ?? '' }),
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: t('common.cancel'), text: true },
    acceptProps: { label: t('common.delete'), severity: 'danger' },
    accept: async () => {
      try {
        await appointments.remove(appointment.id)
        notify.success(t('common.deleted'))
      } catch (err) {
        notify.error(err)
      }
    }
  })
}

// --- create / edit dialog -------------------------------------------------
const dialogOpen = ref(false)
const saving = ref(false)
const editing = ref<Appointment | null>(null)
const patientSuggestions = ref<Patient[]>([])
const form = reactive({
  patient: null as Patient | null,
  scheduledAt: null as Date | null,
  duration: 30,
  reason: 'consultation' as AppointmentReason,
  notes: '',
  fee: 0 as number | null,
  currency: 'EUR'
})
const feeDecimals = computed(() => currencyDecimals(form.currency))
// Same rule as the API: the fee is frozen once paid or while a checkout is open
const feeLocked = computed(() => !!editing.value && (!!editing.value.paid_at || editing.value.payment?.status === 'pending'))

async function searchPatients(event: AutoCompleteCompleteEvent) {
  try {
    patientSuggestions.value = (await patientsApi.list({ search: event.query, per_page: 20 })).data
  } catch (err) {
    notify.error(err)
  }
}

function openCreate() {
  editing.value = null
  errors.clear()
  Object.assign(form, { patient: null, scheduledAt: null, duration: 30, reason: 'consultation', notes: '', fee: 0, currency: user.tenant?.currency ?? 'EUR' })
  dialogOpen.value = true
}

function openEdit(appointment: Appointment) {
  editing.value = appointment
  errors.clear()
  Object.assign(form, {
    patient: appointment.patient ?? null,
    scheduledAt: wallTimeToDate(appointment.scheduled_at),
    duration: appointment.duration_minutes,
    reason: appointment.reason,
    notes: appointment.notes ?? '',
    fee: fromMinor(appointment.fee_cents, appointment.currency),
    currency: appointment.currency
  })
  dialogOpen.value = true
}

async function save() {
  saving.value = true
  errors.clear()
  const payload = {
    patient_id: form.patient?.id ?? 0,
    // Wall time; the API reads it in the user's timezone
    scheduled_at: form.scheduledAt ? dateToWallTime(form.scheduledAt) : '',
    duration_minutes: form.duration,
    reason: form.reason,
    notes: form.notes || null,
    // Not sent while frozen, so editing other fields of a paid visit still works
    ...(feeLocked.value ? {} : { fee_cents: toMinor(form.fee, form.currency), currency: form.currency })
  }
  try {
    if (editing.value) await appointments.update(editing.value.id, payload)
    else await appointments.create(payload)
    notify.success(t('common.saved'))
    dialogOpen.value = false
  } catch (err) {
    if (!errors.capture(err)) notify.error(err)
  } finally {
    saving.value = false
  }
}

// --- visit fee payment -------------------------------------------------------
const payments = usePayments(() => table.reload())
const paying = ref<Appointment | null>(null)
const payOpen = ref(false)
const payLoading = ref(false)

function openPay(appointment: Appointment) {
  paying.value = appointment
  payOpen.value = true
}

async function pay(currency: string) {
  if (!paying.value) return
  payLoading.value = true
  const appointment = paying.value
  // Leaves the page for the provider's checkout on success
  await payments.start(() => appointmentsApi.pay(appointment.id, currency === appointment.currency ? null : currency))
  payLoading.value = false
}

onMounted(() => {
  void table.load()
  // Deep link from the dashboard's "New visit" button: open the dialog, then drop the flag
  if (route.query.new === '1') {
    openCreate()
    const { new: _new, ...rest } = route.query
    void router.replace({ query: rest })
  }
})
</script>

<style scoped>
.fee-cell {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  flex-wrap: wrap;
}
</style>
