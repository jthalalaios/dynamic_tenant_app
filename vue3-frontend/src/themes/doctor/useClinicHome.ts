import { computed, ref, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, appointmentsApi, doctorApi } from '../../api'
import { useAccessStore, useAuthStore, usePresenceStore, useUserStore } from '../../stores'
import { useNotify } from '../../composables/useNotify'
import { useFormatters } from '../../composables/useFormatters'
import { snakeToCamel } from '../../helpers/text'
import type { Visitor } from '../../types/app'
import type { Appointment, DoctorDashboard } from '../../types/models'

/**
 * What the clinic home page shows beside its hero, per viewer:
 * - `queue`: doctors and administrators (appointments.check-in): today's real check-in queue and numbers;
 * - `mine`: any other signed-in clinic account (appointments.self): only their own upcoming visits;
 * - `none`: guests, unverified accounts, other workspaces and users with neither right: nothing.
 */
export type ClinicHomeMode = 'none' | 'queue' | 'mine'

const ACTIVE_STATUSES: Appointment['status'][] = ['scheduled', 'checked_in', 'in_progress']
/** A carousel, not a list: the full history lives on My visits */
const MY_VISITS_PREVIEW = 10

export function useClinicHome(enabled: Ref<boolean>) {
  const { t } = useI18n()
  const auth = useAuthStore()
  const user = useUserStore()
  const access = useAccessStore()
  const presence = usePresenceStore()
  const notify = useNotify()
  const fmt = useFormatters()

  const mode = computed<ClinicHomeMode>(() => {
    // The doctor API answers clinic accounts only, and only once their email is confirmed
    if (!enabled.value || !auth.isAuthenticated || user.mustVerifyEmail || !user.isDoctorTenant) return 'none'
    if (access.can('appointments.check-in')) return 'queue'
    if (access.can('appointments.self')) return 'mine'
    return 'none'
  })

  const appointments = ref<Appointment[]>([])
  const stats = ref<DoctorDashboard['stats'] | null>(null)
  const loaded = ref(false)
  const busyId = ref<number | null>(null)
  /** Drops answers to superseded loads (signing out, switching account mid-request) */
  let generation = 0

  async function load(): Promise<void> {
    const current = mode.value
    const id = ++generation
    appointments.value = []
    stats.value = null
    loaded.value = false
    if (current === 'none') return

    try {
      if (current === 'queue') {
        const dashboard = await doctorApi.dashboard()
        if (id !== generation) return
        appointments.value = dashboard.queue
        stats.value = dashboard.stats
      } else {
        const page = await appointmentsApi.mine({ when: 'upcoming', per_page: MY_VISITS_PREVIEW })
        if (id !== generation) return
        appointments.value = page.data
      }
    } catch (err) {
      if (id === generation) notify.error(err)
    } finally {
      if (id === generation) loaded.value = true
    }
  }

  watch(mode, () => void load(), { immediate: true })

  const visitors = computed<Visitor[]>(() =>
    appointments.value
      .filter((a) => ACTIVE_STATUSES.includes(a.status))
      .map((a) => ({
        id: a.id,
        name: a.patient?.full_name ?? '—',
        // Today's queue needs the time only; own visits may be on another day
        time: mode.value === 'queue' ? fmt.time(a.scheduled_at) : fmt.dateTime(a.scheduled_at),
        reason: snakeToCamel(a.reason),
        status: a.status === 'scheduled' ? 'waiting' : 'checkedIn',
        canCheckIn: a.abilities.check_in,
        canUndo: a.abilities.undo_check_in,
        isMine: a.is_mine
      }))
  )

  async function act(visitor: Visitor, request: (id: number) => Promise<unknown>, done: string): Promise<void> {
    busyId.value = visitor.id
    try {
      await request(visitor.id)
      notify.success(done, visitor.name)
      await load()
    } catch (err) {
      // The server is the authority on presence: resync if it says we're offline
      if (err instanceof ApiError && err.code === 'user_offline') await presence.refresh().catch(() => {})
      notify.error(err)
    } finally {
      busyId.value = null
    }
  }

  const checkIn = (visitor: Visitor) => act(visitor, appointmentsApi.checkIn, t('doctor.dashboard.checkedInToast', { name: visitor.name }))
  const undoCheckIn = (visitor: Visitor) =>
    act(visitor, appointmentsApi.undoCheckIn, t('doctor.dashboard.checkInUndoneToast', { name: visitor.name }))

  return { mode, visitors, stats, loaded, busyId, presence, checkIn, undoCheckIn }
}
