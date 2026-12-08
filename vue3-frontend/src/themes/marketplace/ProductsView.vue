<template>
  <main class="page">
    <PageHeader :eyebrow="t('nav.products')" :title="t('marketplace.products.title')" :subtitle="t('marketplace.products.subtitle')">
      <template #actions>
        <Button v-if="$can('products.create')" :label="t('marketplace.dashboard.newProduct')" icon="pi pi-plus" @click="openCreate" />
      </template>
    </PageHeader>

    <BaseCard>
      <div class="table-toolbar">
        <IconField>
          <InputIcon class="pi pi-search" />
          <InputText v-model="products.filters.search" :placeholder="t('marketplace.products.search')" :aria-label="t('marketplace.products.search')" maxlength="100" @input="table.applyDebounced" />
        </IconField>
      </div>

      <DataTable v-bind="table.bindings.value" stripedRows @page="table.onPage">
        <template #empty>{{ t('common.noResults') }}</template>
        <Column :header="t('marketplace.products.image')" headerClass="product-thumb-col">
          <template #body="{ data }">
            <img v-if="data.image" class="product-thumb" :src="data.image.urls.thumb" alt="" width="48" height="48" loading="lazy" decoding="async" />
            <span v-else class="product-thumb product-thumb--empty" aria-hidden="true"><i class="pi pi-image"></i></span>
          </template>
        </Column>
        <Column field="sku" header="SKU" />
        <Column field="name" :header="t('marketplace.products.name')" />
        <Column :header="t('marketplace.products.category')">
          <template #body="{ data }">{{ data.category ?? '—' }}</template>
        </Column>
        <Column :header="t('marketplace.products.price')">
          <template #body="{ data }"><MoneyAmount :cents="data.price_cents" :currency="data.currency" /></template>
        </Column>
        <Column :header="t('marketplace.products.stock')">
          <template #body="{ data }">
            <Tag :value="String(data.stock)" :severity="data.stock === 0 ? 'danger' : data.stock < 10 ? 'warn' : 'success'" rounded />
          </template>
        </Column>
        <Column :header="t('common.status')">
          <template #body="{ data }">
            <Tag :value="data.is_active ? t('common.active') : t('common.inactive')" :severity="data.is_active ? 'success' : 'secondary'" rounded />
          </template>
        </Column>
        <Column :header="t('common.actions')" headerClass="row-actions">
          <template #body="{ data }">
            <div class="row-actions">
              <Button v-if="$can('products.update')" icon="pi pi-pencil" text rounded size="small" :aria-label="t('common.edit')" @click="openEdit(data)" />
              <Button v-if="$can('products.delete')" icon="pi pi-trash" text rounded size="small" severity="danger" :aria-label="t('common.delete')" @click="confirmDelete(data)" />
            </div>
          </template>
        </Column>
      </DataTable>
    </BaseCard>

    <Dialog v-model:visible="dialogOpen" modal :header="editing ? t('marketplace.products.edit') : t('marketplace.dashboard.newProduct')" :style="{ width: 'min(640px, 95vw)' }">
      <form id="product-form" class="dialog-form" @submit.prevent="save" novalidate>
        <div v-if="$can('products.update')" class="field field--full">
          <label>{{ t('marketplace.products.image') }}</label>
          <!-- Existing product: stored at once. New product: held until the product exists -->
          <ImageUploader
            :key="editing?.id ?? 'new'"
            :current="editing?.image ?? null"
            collection="product"
            previewVariant="card"
            :upload="editing ? uploadImage : undefined"
            :remove="editing ? removeImage : undefined"
            v-model:pending="pendingImage"
          />
        </div>
        <div class="field">
          <label for="sku">SKU</label>
          <InputText id="sku" v-model="form.sku" :invalid="!!errors.first('sku')" fluid />
          <small v-if="errors.first('sku')" class="field-error">{{ errors.first('sku') }}</small>
        </div>
        <div class="field">
          <label for="name">{{ t('marketplace.products.name') }}</label>
          <InputText id="name" v-model="form.name" :invalid="!!errors.first('name')" fluid />
          <small v-if="errors.first('name')" class="field-error">{{ errors.first('name') }}</small>
        </div>
        <div class="field">
          <label for="price">{{ t('marketplace.products.price') }}</label>
          <!-- :key re-creates the input when the currency changes, so it re-reads its decimals -->
          <InputNumber
            :key="form.currency"
            inputId="price"
            v-model="form.price"
            mode="currency"
            :currency="form.currency"
            :locale="prefs.intl"
            :minFractionDigits="priceDecimals"
            :maxFractionDigits="priceDecimals"
            :min="0"
            :invalid="!!errors.first('price_cents')"
            fluid
          />
          <small v-if="errors.first('price_cents')" class="field-error">{{ errors.first('price_cents') }}</small>
        </div>
        <div class="field">
          <label for="currency">{{ t('marketplace.products.currency') }}</label>
          <CurrencySelector v-model="form.currency" />
          <small v-if="errors.first('currency')" class="field-error">{{ errors.first('currency') }}</small>
        </div>
        <div class="field">
          <label for="stock">{{ t('marketplace.products.stock') }}</label>
          <InputNumber inputId="stock" v-model="form.stock" :min="0" showButtons fluid />
        </div>
        <div class="field">
          <label for="category">{{ t('marketplace.products.category') }}</label>
          <InputText id="category" v-model="form.category" fluid />
        </div>
        <div class="field field--full">
          <label for="description">{{ t('marketplace.products.description') }}</label>
          <Textarea id="description" v-model="form.description" rows="3" autoResize fluid />
        </div>
        <div class="field field--full toggle-field">
          <ToggleSwitch inputId="is_active" v-model="form.is_active" />
          <label for="is_active">{{ t('common.active') }}</label>
        </div>
      </form>
      <template #footer>
        <Button :label="t('common.cancel')" text @click="dialogOpen = false" />
        <Button :label="t('common.save')" type="submit" form="product-form" :loading="saving" />
      </template>
    </Dialog>
  </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useConfirm } from 'primevue/useconfirm'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Tag from 'primevue/tag'
import Textarea from 'primevue/textarea'
import ToggleSwitch from 'primevue/toggleswitch'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import PageHeader from '../../components/shared/PageHeader.vue'
import MoneyAmount from '../../components/shared/MoneyAmount.vue'
import CurrencySelector from '../../components/shared/CurrencySelector.vue'
import ImageUploader from '../../components/shared/ImageUploader.vue'
import { ApiError, productsApi, type UploadOptions } from '../../api'
import { usePreferencesStore, useProductsStore, useUserStore } from '../../stores'
import { useListTable } from '../../composables/useListTable'
import { useNotify } from '../../composables/useNotify'
import { useFormErrors } from '../../composables/useFormErrors'
import { currencyDecimals, fromMinor, toMinor } from '../../helpers/money'
import type { StoreProduct } from '../../types/models'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const confirm = useConfirm()
const notify = useNotify()
const errors = useFormErrors()
const prefs = usePreferencesStore()
const user = useUserStore()
const products = useProductsStore()
const table = useListTable(products)

const dialogOpen = ref(false)
const saving = ref(false)
const editing = ref<StoreProduct | null>(null)
// New products are priced in the workspace's currency
const emptyForm = () => ({ sku: '', name: '', price: 0 as number | null, currency: user.tenant?.currency ?? 'EUR', stock: 0 as number | null, category: '', description: '', is_active: true })
const form = reactive(emptyForm())
const priceDecimals = computed(() => currencyDecimals(form.currency))
/** Picture chosen for a product that does not exist yet: uploaded right after creating it */
const pendingImage = ref<File | null>(null)

/** Show a product's new state in the open dialog and in the table, without reloading the page */
function applyProduct(product: StoreProduct) {
  if (editing.value?.id === product.id) editing.value = product
  products.upsert(product)
}

async function uploadImage(file: File, options: UploadOptions) {
  if (!editing.value) return
  applyProduct(await productsApi.uploadImage(editing.value.id, file, options))
  notify.success(t('uploads.saved'))
}

async function removeImage() {
  if (!editing.value) return
  applyProduct(await productsApi.removeImage(editing.value.id))
  notify.success(t('uploads.removed'))
}

function openCreate() {
  editing.value = null
  pendingImage.value = null
  errors.clear()
  Object.assign(form, emptyForm())
  dialogOpen.value = true
}

function openEdit(product: StoreProduct) {
  editing.value = product
  errors.clear()
  Object.assign(form, {
    sku: product.sku,
    name: product.name,
    price: fromMinor(product.price_cents, product.currency),
    currency: product.currency,
    stock: product.stock,
    category: product.category ?? '',
    description: product.description ?? '',
    is_active: product.is_active
  })
  dialogOpen.value = true
}

async function save() {
  saving.value = true
  errors.clear()
  const payload = {
    sku: form.sku,
    name: form.name,
    price_cents: toMinor(form.price, form.currency),
    currency: form.currency,
    stock: form.stock ?? 0,
    category: form.category || null,
    description: form.description || null,
    is_active: form.is_active
  }
  try {
    if (editing.value) {
      await products.update(editing.value.id, payload)
    } else {
      const created = await products.create(payload)
      if (pendingImage.value) {
        // The product exists either way; a failed picture is reported, not fatal
        try {
          products.upsert(await productsApi.uploadImage(created.id, pendingImage.value))
        } catch (err) {
          const apiError = ApiError.from(err)
          notify.warn(t('uploads.savedWithoutPicture', { reason: apiError.firstError('image') ?? apiError.message }))
        }
        pendingImage.value = null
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

function confirmDelete(product: StoreProduct) {
  confirm.require({
    header: t('common.confirmDeleteTitle'),
    message: t('marketplace.products.confirmDelete', { name: product.name }),
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: t('common.cancel'), text: true },
    acceptProps: { label: t('common.delete'), severity: 'danger' },
    accept: async () => {
      try {
        await products.remove(product.id)
        notify.success(t('common.deleted'))
      } catch (err) {
        notify.error(err)
      }
    }
  })
}

onMounted(() => {
  void table.load()
  // Deep link from the dashboard's "New product" button: open the dialog, then drop the flag
  if (route.query.new === '1') {
    openCreate()
    const { new: _new, ...rest } = route.query
    void router.replace({ query: rest })
  }
})
</script>

<style scoped>
.product-thumb {
  display: grid;
  place-items: center;
  width: 48px;
  height: 48px;
  border-radius: 10px;
  object-fit: cover;
  background: var(--surface-elevated);
}
.product-thumb--empty {
  color: var(--muted);
  border: 1px dashed var(--border);
}
:deep(.product-thumb-col) {
  width: 72px;
}
.toggle-field {
  display: flex !important;
  align-items: center;
  gap: 0.6rem;
}
</style>
