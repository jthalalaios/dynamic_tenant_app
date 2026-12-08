import { appointmentsApi, myOrdersApi, ordersApi, patientsApi, productsApi, usersApi } from '../../api'
import type { AppointmentPayload, PatientPayload, ProductPayload, TeamMemberPayload } from '../../api'
import { todayIn } from '../../helpers/timezone'
import type { Appointment, AppointmentStatus, Order, OrderStatus, Patient, StoreProduct, TeamMember } from '../../types/models'
import { usePreferencesStore } from '../preferences'
import { defineListStore } from './defineListStore'

export { DEFAULT_PER_PAGE, PER_PAGE_OPTIONS, invalidateListStores, resetListStores, type ListStore } from './defineListStore'

/** Team members (100k+ per workspace): by name, filtered by text and role */
export const useUsersStore = defineListStore<TeamMember, { search: string; role_id: number | null }, TeamMemberPayload>('users', {
  fetch: usersApi.list,
  filters: () => ({ search: '', role_id: null }),
  numeric: ['role_id'],
  mutations: usersApi
})

export const usePatientsStore = defineListStore<Patient, { search: string }, PatientPayload>('patients', {
  fetch: patientsApi.list,
  filters: () => ({ search: '' }),
  mutations: patientsApi
})

/** Visits; by default today's, "today" being the user's own day (their time zone, not the browser's) */
export const useAppointmentsStore = defineListStore<Appointment, { date: string; status: AppointmentStatus | '' }, AppointmentPayload>(
  'appointments',
  {
    fetch: appointmentsApi.list,
    filters: () => ({ date: todayIn(usePreferencesStore().timezone), status: '' }),
    mutations: appointmentsApi
  }
)

/** The signed-in patient's own visits: upcoming (from today, soonest first) or past (latest first) */
export const useMyVisitsStore = defineListStore<Appointment, { when: 'upcoming' | 'past' }>('my-visits', {
  fetch: appointmentsApi.mine,
  filters: () => ({ when: 'upcoming' })
})

export const useProductsStore = defineListStore<StoreProduct, { search: string }, ProductPayload>('products', {
  fetch: productsApi.list,
  filters: () => ({ search: '' }),
  mutations: productsApi
})

/** Orders are placed from their own dialog and never edited, only moved through their statuses */
export const useOrdersStore = defineListStore<Order, { search: string; status: OrderStatus | '' }>('orders', {
  fetch: ordersApi.list,
  filters: () => ({ search: '', status: '' })
})

/** The signed-in customer's own orders (bought through the cart), newest first */
export const useMyOrdersStore = defineListStore<Order, { status: OrderStatus | '' }>('my-orders', {
  fetch: myOrdersApi.list,
  filters: () => ({ status: '' })
})
