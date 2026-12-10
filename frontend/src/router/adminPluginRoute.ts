import type { RouteRecordRaw } from 'vue-router'

/**
 * The Admin page of a plugin, such as Admin › Meeting notes. It mounts the
 * same plugin entry as `/plugins/:pluginName` and asks it for its admin view
 * only, so the page sits under Admin and the rail keeps Admin lit.
 */
export const adminPluginRoute: RouteRecordRaw = {
  path: '/admin/plugins/:pluginName',
  name: 'admin-plugin-view',
  component: () => import('@/views/PluginView.vue'),
  meta: {
    requiresAuth: true,
    requiresAdmin: true,
    titleKey: 'pageTitles.plugins',
    i18n: ['tools'],
  },
}
