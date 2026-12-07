<template>
  <span class="money">
    <span class="money__value">{{ fmt.money(cents, currency) }}</span>
    <small v-if="approx" class="money__approx" :title="t('currency.approxHint')">{{ approx }}</small>
  </span>
</template>

<script lang="ts" setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFormatters } from '../../composables/useFormatters'

/**
 * An amount in its own currency (exact decimals for that currency), with the approximate
 * value in the viewer's display currency underneath when they differ.
 */
const props = withDefaults(defineProps<{ cents: number; currency: string; convert?: boolean }>(), { convert: true })

const { t } = useI18n()
const fmt = useFormatters()
const approx = computed(() => (props.convert ? fmt.approx(props.cents, props.currency) : null))
</script>

<style scoped>
.money {
  display: inline-flex;
  flex-direction: column;
  line-height: 1.25;
}
.money__value {
  font-variant-numeric: tabular-nums;
}
.money__approx {
  color: var(--muted);
  font-size: 0.78rem;
  font-variant-numeric: tabular-nums;
}
</style>
