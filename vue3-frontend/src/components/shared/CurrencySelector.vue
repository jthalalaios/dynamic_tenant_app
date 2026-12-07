<template>
  <Select
    :modelValue="modelValue ?? prefs.currency"
    :options="options"
    optionLabel="label"
    optionValue="value"
    filter
    :filterFields="['value', 'label']"
    :filterPlaceholder="t('common.search')"
    :aria-label="t('currency.label')"
    :size="compact ? 'small' : undefined"
    :class="['currency-select', { 'currency-select--compact': compact }]"
    :fluid="!compact"
    @update:modelValue="onChange"
  >
    <template #value="{ value }">
      <span v-if="value">{{ compact ? `${value} ${symbol(value)}` : labelFor(value) }}</span>
    </template>
  </Select>
</template>

<script lang="ts" setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Select from 'primevue/select'
import { useCurrencyStore, usePreferencesStore } from '../../stores'
import { usePreferenceActions } from '../../composables/usePreferenceActions'
import { currencyName, currencySymbol } from '../../helpers/money'

/**
 * Supported currencies. Without v-model it edits the user's display currency (saved to the
 * profile when signed in); with v-model it is a plain picker (e.g. a product's price currency).
 */
const props = withDefaults(defineProps<{ modelValue?: string | null; compact?: boolean }>(), { modelValue: undefined, compact: false })
const emit = defineEmits<{ 'update:modelValue': [code: string] }>()

const { t } = useI18n()
const prefs = usePreferencesStore()
const currencies = useCurrencyStore()
const { changeCurrency } = usePreferenceActions()

const symbol = (code: string) => currencySymbol(code)
const labelFor = (code: string) => `${code} · ${currencyName(code, prefs.intl)} (${symbol(code)})`

const options = computed(() => currencies.codes.map((code) => ({ value: code, label: labelFor(code) })))

function onChange(code: string) {
  if (!code) return
  if (props.modelValue !== undefined) {
    emit('update:modelValue', code)
  } else if (code !== prefs.currency) {
    void changeCurrency(code)
  }
}
</script>

<style scoped>
.currency-select--compact {
  max-width: 9rem;
}
</style>
