export type TenantType = 'doctor' | 'marketplace'

export interface Tenant {
  id: number
  name: string
  slug: string
  type: TenantType
  timezone: string
  locale: string
  /** Default currency of new products, orders and fees */
  currency: string
}

/**
 * A stored image, re-encoded by the API as WebP at fixed sizes: one URL per variant
 * (avatars: sm 96px, md 256px, lg 512px; products: thumb 160px, card 640×480, large ≤1600px).
 * URLs are immutable (a new upload gets new ones), so browsers cache them for good.
 */
export interface MediaImage {
  id: number
  /** Size of the uploaded (oriented) source */
  width: number
  height: number
  urls: Record<string, string>
}

export interface SessionUser {
  id: number
  name: string
  email: string
  timezone: string | null
  locale: string | null
  /** Own display currency; null = the workspace's */
  currency: string | null
  avatar: MediaImage | null
  last_login_at: string | null
  email_verified_at: string | null
  /** True while app features are locked until the email is verified */
  must_verify_email: boolean
}

export interface AccessSnapshot {
  is_admin: boolean
  roles: string[]
  permissions: string[]
}

/** Bootstrap payload from GET /auth/me (and embedded in login/register responses) */
export interface Session {
  user: SessionUser
  tenant: Tenant
  access: AccessSnapshot
  /** Effective preferences as resolved by the API */
  preferences: { timezone: string; locale: string; currency: string }
}

export interface TokenResponse {
  token_type: 'Bearer'
  access_token: string
  /** Seconds until the token expires */
  expires_in: number
  session: Session
}

export interface Role {
  id: number
  name: string
  slug: string
  description: string | null
  is_admin: boolean
  is_system: boolean
  permissions?: string[]
  users_count?: number
}

export interface TeamMember {
  id: number
  name: string
  email: string
  timezone: string | null
  locale: string | null
  currency: string | null
  is_active: boolean
  last_login_at: string | null
  created_at: string
  avatar: MediaImage | null
  roles?: Role[]
}

export interface Permission {
  id: number
  name: string
  group: string
  scope: string
  description: string | null
}

export interface PermissionGroup {
  group: string
  permissions: Permission[]
}

export interface Patient {
  id: number
  first_name: string
  last_name: string
  full_name: string
  email: string | null
  phone: string | null
  date_of_birth: string | null
  gender: 'female' | 'male' | 'other' | null
  /** Staff only: absent when a patient reads their own record */
  notes?: string | null
  /** Member account linked to the record (patient self-service) */
  account?: PatientAccount | null
  created_at: string
}

export interface PatientAccount {
  id: number
  name: string
  email: string
}

export type AppointmentStatus = 'scheduled' | 'checked_in' | 'in_progress' | 'completed' | 'cancelled' | 'no_show'
export type AppointmentReason = 'consultation' | 'follow_up' | 'new_patient' | 'exam'

export interface UserRef {
  id: number
  name: string
}

export interface Appointment {
  id: number
  /** ISO-8601 in the viewer's timezone */
  scheduled_at: string
  duration_minutes: number
  reason: AppointmentReason
  status: AppointmentStatus
  allowed_transitions: AppointmentStatus[]
  checked_in_at: string | null
  completed_at: string | null
  /** Staff only: absent when a patient reads their own visit */
  notes?: string | null
  /** The viewer is this visit's patient (no need to be online to act on it) */
  is_mine: boolean
  /** What the viewer may do now: their rights and the status machine, as decided by the API */
  abilities: AppointmentAbilities
  /** Visit fee in minor units of `currency` (0 = not billed) */
  fee_cents: number
  currency: string
  paid_at: string | null
  /** A card checkout can be started now */
  can_pay: boolean
  /** Latest checkout attempt */
  payment?: Payment | null
  patient?: Patient
  doctor?: UserRef | null
  checked_in_by?: UserRef | null
}

export interface AppointmentAbilities {
  check_in: boolean
  undo_check_in: boolean
  cancel: boolean
}

export interface Presence {
  online: boolean
  started_at: string | null
  last_heartbeat_at: string | null
  timeout_minutes: number
}

export interface DoctorDashboard {
  stats: {
    scheduled: number
    waiting: number
    checked_in: number
    completed: number
    patients: number
    staff_online: number
  }
  queue: Appointment[]
}

export interface ReportSummary {
  days: number
  total: number
  by_status: { label: AppointmentStatus; total: number }[]
  by_reason: { label: AppointmentReason; total: number }[]
  /** Visit fees collected online over the period, in the base currency */
  revenue_cents: number
  revenue_currency: string
}

export interface StoreProduct {
  id: number
  sku: string
  name: string
  description: string | null
  category: string | null
  price_cents: number
  currency: string
  stock: number
  is_active: boolean
  image: MediaImage | null
  created_at: string
}

/** A product as shoppers see it (public catalogue, carts) */
export interface CatalogProduct {
  id: number
  sku: string
  name: string
  description: string | null
  category: string | null
  /** Minor units of `currency` */
  price_cents: number
  currency: string
  stock: number
  /** For sale and in stock */
  is_available: boolean
  /** Variants: thumb / card / large */
  image: MediaImage | null
}

export interface CartLine {
  product_id: number
  quantity: number
  /** Checkout would accept this line as it stands (for sale, enough stock) */
  is_available: boolean
  /** In the product's own currency */
  line_total_cents: number
  currency: string
  product: CatalogProduct
}

/** The signed-in customer's cart (GET /marketplace/cart) */
export interface Cart {
  items: CartLine[]
  /** Units across every line */
  count: number
  /** Lines that can be bought, in `currency`; null without exchange rates */
  subtotal_cents: number | null
  currency: string
  max_lines: number
  max_quantity: number
}

export type OrderStatus = 'pending' | 'paid' | 'shipped' | 'delivered' | 'cancelled'

export interface OrderItem {
  id: number
  product_id: number | null
  product_name: string
  /** Product currency and price before conversion into the order's currency */
  source_currency: string | null
  source_unit_price_cents: number | null
  unit_price_cents: number
  quantity: number
  line_total_cents: number
}

export interface Order {
  id: number
  number: string
  customer_name: string
  customer_email: string | null
  status: OrderStatus
  allowed_transitions: OrderStatus[]
  total_cents: number
  currency: string
  /** Total in the base currency (null for legacy orders in another currency) */
  base_total_cents: number | null
  base_currency: string
  paid_at: string | null
  can_pay: boolean
  payment?: Payment | null
  items_count?: number
  items?: OrderItem[]
  placed_by?: UserRef | null
  created_at: string
}

export interface MarketplaceDashboard {
  stats: {
    products: number
    active_products: number
    units_in_stock: number
    low_stock: number
    orders_today: number
    pending_orders: number
    revenue_cents: number
    revenue_currency: string
  }
  low_stock: StoreProduct[]
  recent_orders: Order[]
}

export interface TopProduct {
  name: string
  units: number
  /** In `currency`, the base currency */
  revenue_cents: number
  currency: string
}

export type PaymentStatus = 'pending' | 'succeeded' | 'failed' | 'expired' | 'cancelled' | 'refunded' | 'needs_refund'

/** A card checkout attempt for an order or a visit fee */
export interface Payment {
  /** UUID */
  id: string
  status: PaymentStatus
  provider: string
  amount_cents: number
  currency: string
  base_amount_cents: number
  base_currency: string
  /** Units of `currency` per 1 unit of the item's own currency */
  exchange_rate: string
  /** Only while the checkout can still be completed */
  checkout_url: string | null
  expires_at: string | null
  paid_at: string | null
  failure_code: string | null
  payable: { type: 'order' | 'appointment'; id: number }
  created_at: string
}

/** Public card of a chat participant (messages, mutes, members, presence) */
export interface ChatMember {
  id: number
  name: string
  is_admin: boolean
}

/** Who may enter a room: everyone, administrators only, or members of the listed roles */
export type ChatAudience = 'everyone' | 'admins' | 'roles'

export interface ChatRoleRef {
  id: number
  name: string
  slug: string
}

/** A workspace role offered when choosing a room's audience */
export interface ChatRoleOption extends ChatRoleRef {
  is_admin: boolean
  /** Non-admins may only open rooms to roles they hold */
  assignable: boolean
}

export interface ChatMessage {
  id: number
  room_id: number
  body: string
  /** null once the author's account was removed */
  user: ChatMember | null
  created_at: string
}

export interface ChatRoom {
  id: number
  name: string
  slug: string
  description: string | null
  /** PrimeIcons name without the `pi-` prefix */
  icon: string
  /** The workspace's Global room: always open to everyone, cannot be deleted */
  is_default: boolean
  /** Locked: only administrators may post */
  is_locked: boolean
  /** false = live room (the Global room): messages arrive in real time and are never stored, so there is no history */
  keeps_history: boolean
  audience: ChatAudience
  /** Allowed roles when the audience is "roles" */
  roles?: ChatRoleRef[]
  /** Viewer specific, only on the room list */
  unread_count?: number
  last_message?: ChatMessage | null
  created_at: string
}

export interface ChatMute {
  id: number
  user: ChatMember | null
  /** null = muted in every room */
  room_id: number | null
  reason: string | null
  /** null = until someone lifts it */
  expires_at: string | null
  muted_by: ChatMember | null
  created_at: string
}
