import type { AppDomainConfig } from '../types/app'

/**
 * Per-theme landing page: which icons and cards Home shows. Texts come from `home.<id>.*` (i18n).
 */
export const appDomains: Record<AppDomainConfig['id'], AppDomainConfig> = {
  doctor: {
    id: 'doctor',
    ctaIcon: 'pi pi-chart-line',
    // Live numbers for doctors come from the API (Home); nothing is made up for anyone else
    metrics: [],
    features: [
      { key: 'appointments', icon: 'pi pi-calendar' },
      { key: 'patients', icon: 'pi pi-id-card' },
      { key: 'reports', icon: 'pi pi-chart-bar' }
    ],
    dashboardRoute: '/clinic'
  },
  marketplace: {
    id: 'marketplace',
    ctaIcon: 'pi pi-shop',
    metrics: [
      { key: 'revenue', icon: 'pi pi-wallet', trend: '+18%', trendDirection: 'up' },
      { key: 'orders', icon: 'pi pi-shopping-cart', trend: '+7%', trendDirection: 'up' },
      { key: 'customers', icon: 'pi pi-users', trend: '+3%', trendDirection: 'up' }
    ],
    features: [
      { key: 'products', icon: 'pi pi-box' },
      { key: 'orders', icon: 'pi pi-truck' },
      { key: 'marketing', icon: 'pi pi-megaphone' }
    ],
    // The public shop: guests browse and fill a cart without an account
    dashboardRoute: '/shop'
  }
}

export function getDomainForTheme(themeName: string): AppDomainConfig {
  return themeName === 'marketplace' ? appDomains.marketplace : appDomains.doctor
}
