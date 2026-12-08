import type { RouteLocationRaw } from 'vue-router'
import type { PermissionCheck } from '../stores/access'
import type { TenantType } from '../types/models'

export interface NavLink {
  key: string
  /** i18n key */
  label: string
  icon: string
  to: string
  /** Shown when the user holds any of these permissions */
  permission?: PermissionCheck
  /** ...and hidden when they hold any of these (a page superseded by a fuller one) */
  hiddenWith?: PermissionCheck
}

export interface NavSection {
  key: string
  label: string
  icon: string
  items: NavLink[]
}

/** Where every signed-in, verified user lands: the home page, with the full menu */
export const LANDING_PATH = '/'

/** Home: open to everyone, first in every signed-in menu */
const HOME_LINK: NavLink = { key: 'home', label: 'common.home', icon: 'pi pi-home', to: LANDING_PATH }

/** Live chat: same page for every tenant type, styled by the active theme. Last of the workspace pages */
const CHAT_LINK: NavLink = { key: 'chat', label: 'nav.chat', icon: 'pi pi-comments', to: '/chat', permission: 'chat.view' }

/** The public shop: guests and every shop account */
const SHOP_LINK: NavLink = { key: 'shop', label: 'nav.shop', icon: 'pi pi-shop', to: '/shop' }

/** Day-to-day menu per tenant type; each entry mirrors its route's permission */
const MAIN_MENU: Record<TenantType, NavLink[]> = {
  doctor: [
    { key: 'dashboard', label: 'nav.dashboard', icon: 'pi pi-th-large', to: '/clinic', permission: 'appointments.check-in' },
    { key: 'appointments', label: 'nav.appointments', icon: 'pi pi-calendar', to: '/clinic/appointments', permission: 'appointments.view' },
    // Patients' own visits; staff see theirs in the full appointment list, so the entry is theirs only
    { key: 'my-visits', label: 'nav.myVisits', icon: 'pi pi-calendar-clock', to: '/clinic/my-visits', permission: 'appointments.self', hiddenWith: 'appointments.view' },
    { key: 'patients', label: 'nav.patients', icon: 'pi pi-id-card', to: '/clinic/patients', permission: 'patients.view' },
    { key: 'reports', label: 'nav.reports', icon: 'pi pi-chart-bar', to: '/clinic/reports', permission: 'reports.view' },
    CHAT_LINK
  ],
  marketplace: [
    { key: 'dashboard', label: 'nav.dashboard', icon: 'pi pi-th-large', to: '/market', permission: ['products.view', 'orders.view'] },
    { key: 'products', label: 'nav.products', icon: 'pi pi-box', to: '/market/products', permission: 'products.view' },
    { key: 'orders', label: 'nav.orders', icon: 'pi pi-shopping-cart', to: '/market/orders', permission: 'orders.view' },
    { key: 'marketing', label: 'nav.marketing', icon: 'pi pi-megaphone', to: '/market/insights', permission: 'marketing.view' },
    // After the staff pages, so staff still land on their dashboard (Home's main button)
    SHOP_LINK,
    // Customers' own orders; staff see every order (theirs included) on the Orders page
    { key: 'my-orders', label: 'nav.myOrders', icon: 'pi pi-receipt', to: '/market/my-orders', permission: 'shop.cart', hiddenWith: 'orders.view' },
    CHAT_LINK
  ]
}

/** Guests' menu: Home, and the shop when previewing the shop theme */
export function guestNavigation(theme: TenantType): NavLink[] {
  return theme === 'marketplace' ? [HOME_LINK, SHOP_LINK] : [HOME_LINK]
}

/** Administration menu, shared by both tenant types */
const ADMIN_SECTION: NavSection = {
  key: 'admin',
  label: 'nav.administration',
  icon: 'pi pi-shield',
  items: [
    { key: 'users', label: 'nav.users', icon: 'pi pi-users', to: '/admin/users', permission: 'users.view' },
    { key: 'roles', label: 'nav.roles', icon: 'pi pi-lock', to: '/admin/roles', permission: 'roles.view' }
  ]
}

function visible(item: NavLink, can: (check?: PermissionCheck) => boolean): boolean {
  return can(item.permission) && !(item.hiddenWith !== undefined && can(item.hiddenWith))
}

export interface Navigation {
  main: NavLink[]
  admin: NavSection | null
}

/**
 * Menu for a user: Home, then the workspace pages their roles allow (a chat-only member gets
 * Home + Chat); admins (who hold every permission) also see the administration section.
 */
export function buildNavigation(type: TenantType, can: (check?: PermissionCheck) => boolean): Navigation {
  const main = [HOME_LINK, ...MAIN_MENU[type].filter((item) => visible(item, can))]
  const adminItems = ADMIN_SECTION.items.filter((item) => visible(item, can))

  return { main, admin: adminItems.length ? { ...ADMIN_SECTION, items: adminItems } : null }
}

/** The first workspace page the user may open (Home's main button); null when there is none */
export function workspaceLinkFor(type: TenantType, can: (check?: PermissionCheck) => boolean): NavLink | null {
  return MAIN_MENU[type].find((item) => visible(item, can)) ?? null
}

/** After sign-in, sign-up or email confirmation: home, or the "verify your email" notice first */
export function landingRoute(mustVerifyEmail: boolean): RouteLocationRaw {
  return mustVerifyEmail ? { name: 'verify-email' } : LANDING_PATH
}
