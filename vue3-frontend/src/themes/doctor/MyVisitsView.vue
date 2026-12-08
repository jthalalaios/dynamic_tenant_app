<template>
  <main class="page">
    <PageHeader :eyebrow="t('nav.myVisits')" :title="t('doctor.myVisits.title')" :subtitle="t('doctor.myVisits.subtitle')" />

    <BaseCard>
      <div class="table-toolbar">
        <div class="table-toolbar__filters">
          <SelectButton
            v-model="visits.filters.when"
            :options="whenOptions"
            optionLabel="label"
            optionValue="value"
            :allowEmpty="false"
            :aria-label="t('doctor.myVisits.title')"
            @change="table.apply"
          />
        </div>
      </div>

      <DataTable v-bind="table.bindings.value" stripedRows @page="table.onPage">
        <template #empty>{{ visits.filters.when === 'past' ? t('doctor.myVisits.emptyPast') : t('doctor.myVisits.emptyUpcoming') }}</template>
        <Column :header="t('doctor.appointments.when')">
          <template #body="{ data }">{{ fmt.dateTime(data.scheduled_at) }}</template>
        </Column>
        <Column :header="t('doctor.appointments.reason')">
          <template #body="{ data }">{{ t(`doctor.reasons.${snakeToCamel(data.reason)}`) }}</template>
        </Column>
        <Column :header="t('doctor.myVisits.doctor')">
          <template #body="{ data }">
            <span v-if="data.doctor">{{ data.doctor.name }}</span>
            <span v-else class="muted">—</span>
          </template>
        </Column>
        <Column :header="t('common.status')">
          <template #body="{ data }"><StatusTag kind="appointment" :status="data.status" /></template>
        </Column>
        <Column :header="t('doctor.appointments.fee')">
          <template #body="{ data }">
            <MoneyAmount v-if="data.fee_cents > 0" :cents="data.fee_cents" :currency="data.currency" />
            <span v-else class="muted">{{ t('doctor.appointments.noFee') }}</span>
          </template>
        </Column>
        <Column :header="t('common.actions')" headerClass="row-actions">
          <template #body="{ data }">
            <!-- Only what the API allows on this visit right now -->
            <div class="row-actions">
              <Button
                v-if="data.abilities.check_in"
                icon="pi pi-check"
                size="small"
                :label="t('cards.checkIn')"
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
                :loading="busyId === data.id"
                @click="undoCheckIn(data)"
              />
              <Button
                v-if="data.abilities.cancel"
                icon="pi pi-times"
                size="small"
                severity="danger"
                text
                :label="t('doctor.appointments.to.cancelled')"
                :disabled="busyId === data.id"
                @click="confirmCancel(data)"
              />
            </div>
          </template>
        </Column>
      </DataTable>
    </BaseCard>
  </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useConfirm } from 'primevue/useconfirm'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import SelectButton from 'primevue/selectbutton'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import PageHeader from '../../components/shared/PageHeader.vue'
import StatusTag from '../../components/shared/StatusTag.vue'
import MoneyAmount from '../../components/shared/MoneyAmount.vue'
import { appointmentsApi } from '../../api'
import { useMyVisitsStore } from '../../stores'
import { useListTable } from '../../composables/useListTable'
import { useNotify } from '../../composables/useNotify'
import { useFormatters } from '../../composables/useFormatters'
import { snakeToCamel } from '../../helpers/text'
import type { Appointment } from '../../types/models'

/**
 * Patient self-service: the signed-in member's own visits. They check in on arrival, undo it
 * if they stepped out, or cancel. Never anyone else's: the API only returns and accepts theirs.
 */
const { t } = useI18n()
const confirm = useConfirm()
const notify = useNotify()
const fmt = useFormatters()

const visits = useMyVisitsStore()
const table = useListTable(visits)

const whenOptions = computed(() => [
  { value: 'upcoming', label: t('doctor.myVisits.upcoming') },
  { value: 'past', label: t('doctor.myVisits.past') }
])

const busyId = ref<number | null>(null)

async function act(visit: Appointment, request: (id: number) => Promise<Appointment>, done: string) {
  busyId.value = visit.id
  try {
    visits.upsert(await request(visit.id))
    notify.success(done)
  } catch (err) {
    notify.error(err)
  } finally {
    busyId.value = null
  }
}

function checkIn(visit: Appointment) {
  return act(visit, appointmentsApi.checkIn, t('doctor.myVisits.checkedIn'))
}

function undoCheckIn(visit: Appointment) {
  return act(visit, appointmentsApi.undoCheckIn, t('doctor.myVisits.checkInUndone'))
}

function confirmCancel(visit: Appointment) {
  confirm.require({
    header: t('doctor.myVisits.cancelTitle'),
    message: t('doctor.myVisits.cancelConfirm', { when: fmt.dateTime(visit.scheduled_at) }),
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: t('common.cancel'), text: true },
    acceptProps: { label: t('doctor.appointments.to.cancelled'), severity: 'danger' },
    accept: () => act(visit, appointmentsApi.cancel, t('doctor.myVisits.cancelled'))
  })
}

onMounted(() => void table.load())
</script>
