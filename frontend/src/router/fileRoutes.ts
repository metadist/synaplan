import type { RouteRecordRaw } from 'vue-router'

/** The library, and a Word, Excel, or PowerPoint file of it in the Collabora editor. */
export const fileRoutes: RouteRecordRaw[] = [
  {
    path: '/files',
    name: 'files',
    component: () => import('@/views/FilesView.vue'),
    meta: { requiresAuth: true, titleKey: 'pageTitles.files', i18n: ['files'], tour: 'library' },
  },
  {
    path: '/files/:id(\\d+)/edit',
    name: 'file-edit',
    component: () => import('@/views/DocumentEditView.vue'),
    meta: { requiresAuth: true, titleKey: 'pageTitles.files', i18n: ['files'] },
  },
]
