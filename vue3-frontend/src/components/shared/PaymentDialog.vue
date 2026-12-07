<template>
  <Dialog :visible="visible" modal :header="t('payments.dialogTitle')" :style="{ width: 'min(440px, 95vw)' }" @update:visible="emit('update:visible', $event)">
    <div class="pay">
      <p class="pay__what">{{ description }}</p>

      <div class="pay__amount">
        <span class="muted">{{ t('payments.amountDue') }}</span>
        <strong>{{ fmt.money(cents, currency) }}</strong>
      </div>

      <div class="field field--full">
        <label>{{ t('payments.payIn') }}</label>
        <CurrencySelector v-model="chargeCurrency" />
      </div>

      <div v-if="chargeCurrency !== currency" class="pay__estimate">
        <template v-if="estimate !== null">
          <span>{{ t('payments.estimate') }}</span>
          <strong>≈ {{ fmt.money(estimate, chargeCurrency) }}</strong>
        </template>
        <span v-else class="muted">{{ t('payments.noRates') }}</span>
        <small class="muted">{{ t('payments.rateNote') }}</small>
      </div>

      <p class="pay__secure muted"><i class="pi pi-lock" aria-hidden="true"></i> {{ t('payments.secureNote') }}</p>
    </div>

    <template #footer>
      <Button :label="t('common.cancel')" text @click="emit('update:visible', false)" />
      <Button :label="t('payments.continue')" icon="pi pi-credit-card" :loading="loading" @click="emit('confirm', chargeCurrency)" />
    </template>
  </Dialog>
</template>

<script lang="ts" setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import CurrencySelector from './CurrencySelector.vue'
import { useCurrencyStore } from '../../stores'
import { useFormatters } from '../../composables/useFormatters'

/**
 * Confirms a card checkout. The customer may pay in another supported currency: the
 * estimate uses the published rates, the API converts the charged amount itself.
 */
const props = defineProps<{ visible: boolean; description: string; cents: number; currency: string; loading?: boolean }>()
const emit = defineEmits<{ 'update:visible': [value: boolean]; confirm: [currency: string] }>()

const { t } = useI18n()
const fmt = useFormatters()
const currencies = useCurrencyStore()
const chargeCurrency = ref(props.currency)

// Every time it opens, start from the item's own currency
watch(() => [props.visible, props.currency] as const, ([open, currency]) => {
  if (open) chargeCurrency.value = currency
})

const estimate = computed(() => currencies.convert(props.cents, props.currency, chargeCurrency.value))
</script>

<style scoped>
.pay {
  display: grid;
  gap: 1rem;
}
.pay__what {
  margin: 0;
  font-weight: 600;
}
.pay__amount,
.pay__estimate {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: baseline;
  gap: 0.25rem 1rem;
}
.pay__amount strong {
  font-size: 1.35rem;
}
.pay__estimate small {
  flex-basis: 100%;
}
.pay__secure {
  margin: 0;
  font-size: 0.85rem;
}
</style>
