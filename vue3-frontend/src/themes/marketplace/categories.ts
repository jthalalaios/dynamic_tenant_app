/** Icon per catalogue category (labels: `marketplace.categories.<key>`); unknown ones get a box */
const CATEGORY_ICONS: Record<string, string> = {
  audio: 'pi pi-headphones',
  wearables: 'pi pi-clock',
  home: 'pi pi-home',
  accessories: 'pi pi-briefcase'
}

export const CATALOG_CATEGORIES = Object.keys(CATEGORY_ICONS)

export function categoryIcon(category: string | null | undefined): string {
  return (category && CATEGORY_ICONS[category]) || 'pi pi-box'
}
