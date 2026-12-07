import type { Product } from '../../types/app'

const sampleProducts: Product[] = [
  { id: 1, name: 'Aurora Headphones', category: 'audio', icon: 'pi pi-headphones', price_cents: 12900, currency: 'EUR', stock: 24, rating: 5 },
  { id: 2, name: 'Pulse Smartwatch', category: 'wearables', icon: 'pi pi-clock', price_cents: 19900, currency: 'EUR', stock: 6, rating: 4 },
  { id: 3, name: 'Nimbus Desk Lamp', category: 'home', icon: 'pi pi-sun', price_cents: 4900, currency: 'EUR', stock: 41, rating: 4 },
  { id: 4, name: 'Voyager Backpack', category: 'accessories', icon: 'pi pi-briefcase', price_cents: 8900, currency: 'EUR', stock: 0, rating: 5 }
]

/** Fresh copy so each view can mutate its own catalog */
export function getSampleProducts(): Product[] {
  return sampleProducts.map((p) => ({ ...p }))
}
