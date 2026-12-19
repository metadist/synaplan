import type { RouteRecordRaw } from 'vue-router'
import {
  distributorRouteGuard,
  partnerCustomersRouteGuard,
  salesPartnersRouteGuard,
} from '@/router/partnerGuards'

/**
 * The partner registry has one page per audience: the operator's registry in
 * Admin, a distributor's numbers, and a manager's customer list. Their route
 * records live together here instead of growing the router's main file.
 */
export const partnerRoutes: RouteRecordRaw[] = [
  {
    path: '/admin/sales-partners',
    name: 'admin-sales-partners',
    component: () => import('@/views/SalesPartnersView.vue'),
    meta: {
      requiresAuth: true,
      requiresAdmin: true,
      titleKey: 'pageTitles.adminSalesPartners',
      i18n: ['admin'],
    },
    beforeEnter: salesPartnersRouteGuard,
  },
  {
    path: '/distributor',
    name: 'distributor',
    component: () => import('@/views/DistributorView.vue'),
    meta: { requiresAuth: true, titleKey: 'pageTitles.myPartners', i18n: ['admin'] },
    beforeEnter: distributorRouteGuard,
  },
  {
    path: '/partner/customers',
    name: 'partner-customers',
    component: () => import('@/views/PartnerCustomersView.vue'),
    meta: { requiresAuth: true, titleKey: 'pageTitles.myCustomers', i18n: ['admin'] },
    beforeEnter: partnerCustomersRouteGuard,
  },
]
