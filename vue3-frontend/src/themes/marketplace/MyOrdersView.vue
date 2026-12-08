<template>
  <main class="page">
    <PageHeader :eyebrow="t('nav.myOrders')" :title="t('myOrders.title')" :subtitle="t('myOrders.subtitle')">
      <template #actions>
        <Button :label="t('shop.continueShopping')" icon="pi pi-shop" @click="router.push({ name: 'shop' })" />
      </template>
    </PageHeader>

    <BaseCard>
      <div class="table-toolbar">
        <div class="table-toolbar__filters">
          <Select
            v-model="orders.filters.status"
            :options="statusOptions"
            optionLabel="label"
            optionValue="value"
            showClear
            :placeholder="t('doctor.appointments.anyStatus')"
            :aria-label="t('common.status')"
            @change="table.apply"
          />
        </div>
      </div>

      <DataTable v-model:expandedRows="expanded" v-bind="table.bindings.value" stripedRows :rowClass="rowClass" @page="table.onPage">
        <template #empty>{{ t('myOrders.empty') }}</template>
        <Column expander style="width: 3rem" />
        <Column field="number" :header="t('marketplace.orders.number')" />
        <Column :header="t('marketplace.orders.placedAt')">
          <template #body="{ data }">{{ fmt.dateTime(data.created_at) }}</template>
        </Column>
        <Column field="items_count" :header="t('marketplace.orders.items')" />
        <Column :header="t('marketplace.orders.total')">
          <template #body="{ data }"><MoneyAmount :cents="data.total_cents" :currency="data.currency" /></template>
        </Column>
        <Column :header="t('common.status')">
          <template #body="{ data }"><StatusTag kind="order" :status="data.status" /></template>
        </Column>
        <Column :header="t('payments.column')">
          <template #body="{ data }">
            <StatusTag v-if="data.payment" kind="payment" :status="data.payment.status" />
            <span v-else class="muted" aria-hidden="true">—</span>
          </template>
        </Column>
        <Column :header="t('common.actions')" headerClass="row-actions">
          <template #body="{ data }">
            <div class="row-actions">
              <Button
                v-if="data.can_pay"
                size="small"
                rounded
                severity="contrast"
                icon="pi pi-credit-card"
                :label="t('payments.payByCard')"
                :disabled="busyId !== null"
                @click="openPay(data)"
              />
              <Button
                v-if="isCancellable(data)"
                size="small"
                severity="danger"
                text
                icon="pi pi-times"
                :label="t('marketplace.orders.to.cancelled')"
                :loading="busyId === data.id"
                :disabled="busyId !== null"
                @click="confirmCancel(data)"
              />
            </div>
          </template>
        </Column>

        <template #expansion="{ data }">
          <ul class="order-lines">
            <li v-for="item in data.items ?? []" :key="item.id">
              <span>{{ item.quantity }} × {{ item.product_name }}</span>
              <MoneyAmount :cents="item.line_total_cents" :currency="data.currency" :convert="false" />
            </li>
          </ul>
        </template>
      </DataTable>
    </BaseCard>

    <PaymentDialog
      v-if="paying"
      v-model:visible="payOpen"
      :description="t('marketplace.orders.payTitle', { number: paying.number })"
      :cents="paying.total_cents"
      :currency="paying.currency"
      :loading="payLoading"
      @confirm="pay"
    />
  </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useConfirm } from 'primevue/useconfirm'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Select from 'primevue/select'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import MoneyAmount from '../../components/shared/MoneyAmount.vue'
import PageHeader from '../../components/shared/PageHeader.vue'
import PaymentDialog from '../../components/shared/PaymentDialog.vue'
import StatusTag from '../../components/shared/StatusTag.vue'
import { myOrdersApi } from '../../api'
import { useMyOrdersStore } from '../../stores'
import { useFormatters } from '../../composables/useFormatters'
import { useListTable } from '../../composables/useListTable'
import { useNotify } from '../../composables/useNotify'
import { usePayments } from '../../composables/usePayments'
import type { Order, OrderStatus } from '../../types/models'

/**
 * The customer's own orders, bought through the cart. They pay a pending order by card, or
 * cancel it while it is unpaid (its stock goes back on sale). Never anyone else's orders.
 */
const STATUSES: OrderStatus[] = ['pending', 'paid', 'shipped', 'delivered', 'cancelled']

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const confirm = useConfirm()
const notify = useNotify()
const fmt = useFormatters()

const orders = useMyOrdersStore()
const table = useListTable(orders)
const expanded = ref<Record<number, boolean>>({})
const busyId = ref<number | null>(null)
/** Number of the order just placed from the cart (?placed=…), highlighted once */
const placed = ref(typeof route.query.placed === 'string' ? route.query.placed : null)

const statusOptions = computed(() => STATUSES.map((value) => ({ value, label: t(`status.order.${value}`) })))
const rowClass = (order: Order) => (order.number === placed.value ? 'is-highlighted' : undefined)
const isCancellable = (order: Order) => order.status === 'pending' && order.paid_at === null

function confirmCancel(order: Order): void {
  confirm.require({
    header: t('common.confirmDeleteTitle'),
    message: t('marketplace.orders.confirmCancel', { number: order.number }),
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: t('common.cancel'), text: true },
    acceptProps: { label: t('marketplace.orders.to.cancelled'), severity: 'danger' },
    accept: async () => {
      busyId.value = order.id
      try {
        orders.upsert(await myOrdersApi.cancel(order.id))
        notify.success(t('myOrders.cancelled', { number: order.number }))
      } catch (err) {
        notify.error(err)
        void table.reload()
      } finally {
        busyId.value = null
      }
    }
  })
}

// --- card payment -----------------------------------------------------------
const payments = usePayments(() => table.reload())
const paying = ref<Order | null>(null)
const payOpen = ref(false)
const payLoading = ref(false)

function openPay(order: Order): void {
  paying.value = order
  payOpen.value = true
}

async function pay(currency: string): Promise<void> {
  if (!paying.value) return
  payLoading.value = true
  const order = paying.value
  // Leaves the page for the provider's checkout on success
  await payments.start(() => myOrdersApi.pay(order.id, currency === order.currency ? null : currency))
  payLoading.value = false
}

onMounted(() => {
  // Straight from checkout: the new order is on page 1, shown fresh
  if (placed.value) {
    orders.invalidate()
    const { placed: _placed, ...rest } = route.query
    void router.replace({ query: rest })
  }
  void table.load()
})
</script>

<style scoped>
.order-lines {
  list-style: none;
  margin: 0;
  padding: 0.25rem 0.5rem;
  display: grid;
  gap: 0.35rem;
  max-width: 36rem;
}
.order-lines li {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
}
:deep(.is-highlighted) {
  background: color-mix(in srgb, var(--primary) 10%, transparent) !important;
}
</style>
