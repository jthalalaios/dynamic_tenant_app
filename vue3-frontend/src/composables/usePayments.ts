import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { paymentsApi } from '../api'
import type { Payment } from '../types/models'
import { useNotify } from './useNotify'

const POLL_INTERVAL_MS = 2000
const POLL_ATTEMPTS = 8

/**
 * Card checkout flow shared by orders and visit fees:
 * - start(): asks the API for a hosted checkout and sends the browser there;
 * - on return (?payment=<uuid>&checkout=success|cancelled) polls the payment until the
 *   provider's webhook settled it, reports the outcome and cleans the URL.
 */
export function usePayments(onSettled: () => void | Promise<void>) {
  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()
  const notify = useNotify()

  async function start(request: () => Promise<Payment>): Promise<void> {
    try {
      const payment = await request()
      if (payment.checkout_url) {
        window.location.assign(payment.checkout_url)
        return
      }
      notify.info(t(`payments.status.${payment.status}`))
    } catch (err) {
      notify.error(err)
    }
  }

  async function settle(id: string): Promise<Payment | null> {
    for (let attempt = 0; attempt < POLL_ATTEMPTS; attempt++) {
      try {
        const payment = await paymentsApi.show(id)
        if (payment.status !== 'pending') return payment
      } catch {
        return null
      }
      await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS))
    }
    return null
  }

  async function handleReturn(): Promise<void> {
    const id = typeof route.query.payment === 'string' ? route.query.payment : null
    const outcome = route.query.checkout
    if (!id) return

    const { payment: _p, checkout: _c, ...rest } = route.query
    void router.replace({ query: rest })

    if (outcome === 'cancelled') {
      notify.info(t('payments.returnCancelled'))
      return
    }

    notify.info(t('payments.confirming'))
    const payment = await settle(id)

    if (payment?.status === 'succeeded') notify.success(t('payments.returnSucceeded'))
    else if (payment) notify.warn(t(`payments.status.${payment.status}`))
    else notify.info(t('payments.stillProcessing'))

    await onSettled()
  }

  onMounted(() => void handleReturn())

  return { start }
}
