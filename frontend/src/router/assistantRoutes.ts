import type { RouteRecordRaw } from 'vue-router'
import { assistantsRouteGuard } from '@/router/assistantGuards'

/**
 * The agents' gallery and the page of one agent, kept here instead of growing
 * the router's main file. Both load `config`: the form that adds a schedule
 * reuses the delivery choice of the saved tasks.
 */
export const assistantRoutes: RouteRecordRaw[] = [
  {
    path: '/ai/agents',
    name: 'ai-assistants',
    component: () => import('@/views/AssistantsView.vue'),
    meta: {
      requiresAuth: true,
      titleKey: 'pageTitles.assistants',
      i18n: ['assistants', 'config'],
      tour: 'assistants',
    },
    beforeEnter: assistantsRouteGuard,
  },
  {
    path: '/ai/agents/:id',
    name: 'ai-assistant-builder',
    component: () => import('@/views/AssistantsView.vue'),
    meta: {
      requiresAuth: true,
      titleKey: 'pageTitles.assistantBuilder',
      i18n: ['assistants', 'config'],
    },
    beforeEnter: assistantsRouteGuard,
  },
  // Assistants were renamed to Agents (2026-11); keep old bookmarks working.
  { path: '/ai/assistants', redirect: '/ai/agents' },
  {
    path: '/ai/assistants/:id',
    redirect: (to) => ({ path: `/ai/agents/${String(to.params.id)}`, query: to.query }),
  },
]
