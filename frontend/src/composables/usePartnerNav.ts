import { computed, type Component, type ComputedRef } from 'vue'
import { BuildingStorefrontIcon, UsersIcon } from '@heroicons/vue/24/outline'
import { useI18n } from 'vue-i18n'
import { isIamPartnersEnabled } from './useIamFeature'
import { isDistributor, isPartnerManager } from './usePartnerRole'

export const SALES_PARTNERS_PATH = '/admin/sales-partners'
export const DISTRIBUTOR_PATH = '/distributor'
export const PARTNER_CUSTOMERS_PATH = '/partner/customers'

interface SalesPartnerNavEntry {
  key: string
  path: string
  label: string
  icon: Component
}

/**
 * The Admin entry for the sales-partner registry, in a module of its own like
 * the capacity entry, so the nav builder does not grow with it. Present only
 * while the registry is on; the caller already lists Admin for administrators
 * only. Empty list otherwise, for spreading.
 */
export function salesPartnerNavEntries(label: string): SalesPartnerNavEntry[] {
  if (!isIamPartnersEnabled()) {
    return []
  }
  return [
    { key: 'admin-sales-partners', path: SALES_PARTNERS_PATH, label, icon: BuildingStorefrontIcon },
  ]
}

export type PartnerRoleLinkKey = 'my-partners' | 'my-customers'

export interface PartnerRoleLink {
  /** Stable identifier used for test ids. */
  key: PartnerRoleLinkKey
  path: string
  label: string
  icon: Component
}

/**
 * The account entries of a distributor ("My partners") and of a partner's
 * manager ("My customers"). An account can be both and then gets both. The
 * desktop account menu, the account panel, the phone drawer and the command
 * palette all list these, so they cannot drift apart.
 */
export function partnerRoleLinks(t: (key: string) => string): PartnerRoleLink[] {
  const links: PartnerRoleLink[] = []
  if (isDistributor()) {
    links.push({
      key: 'my-partners',
      path: DISTRIBUTOR_PATH,
      label: t('nav.myPartners'),
      icon: BuildingStorefrontIcon,
    })
  }
  if (isPartnerManager()) {
    links.push({
      key: 'my-customers',
      path: PARTNER_CUSTOMERS_PATH,
      label: t('nav.myCustomers'),
      icon: UsersIcon,
    })
  }
  return links
}

export function usePartnerRoleLinks(): ComputedRef<PartnerRoleLink[]> {
  const { t } = useI18n()
  return computed(() => partnerRoleLinks(t))
}
