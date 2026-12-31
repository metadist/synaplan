import type { RouteRecordRaw } from 'vue-router'

/**
 * The pages another program opens to connect itself to a Synaplan account.
 * All are public: each page checks the session itself and offers sign-in
 * where it needs one, so a guest is not bounced to the chat on the way.
 */
export const connectRoutes: RouteRecordRaw[] = [
  {
    // Partner-platform confirm card (Nextcloud / ownCloud / Outlook).
    // Outlook keeps working when PLATFORM_LINKS is off. Synamail still
    // opens /addin/connect; that route redirects here with client=outlook.
    path: '/connect/platform',
    name: 'platform-connect',
    component: () => import('@/views/PlatformConnectView.vue'),
    meta: {
      requiresAuth: false,
      public: true,
      titleKey: 'pageTitles.platformConnect',
      i18n: ['admin'],
    },
  },
  {
    // Consent for a cloud asking to act for the person (OAuth2). The
    // cloud's server pushed the request; /oauth/authorize sends the
    // browser here with its id under ?request=.
    path: '/connect/cloud',
    name: 'cloud-consent',
    component: () => import('@/views/CloudConsentView.vue'),
    meta: {
      requiresAuth: false,
      public: true,
      titleKey: 'pageTitles.platformConnect',
      i18n: ['admin'],
    },
  },
  {
    // Synaplan Desktop opens this page to connect a computer: the person
    // signs in here and the browser hands a one-time pairing code back to
    // the app on the same computer.
    path: '/connect/desktop',
    name: 'desktop-connect',
    component: () => import('@/views/DesktopConnectView.vue'),
    meta: {
      requiresAuth: false,
      public: true,
      titleKey: 'pageTitles.desktopConnect',
      i18n: ['config'],
    },
  },
  {
    // The address `kilo auth login` prints ends here: the person allows the
    // terminal to use the account. The code in ?code= names the login.
    path: '/connect/coding',
    name: 'coding-connect',
    component: () => import('@/views/CodingConnectView.vue'),
    meta: {
      requiresAuth: false,
      public: true,
      titleKey: 'pageTitles.codingConnect',
      i18n: ['tools'],
    },
  },
  {
    // Kept so Synamail's buildDialogUrl stays unchanged. Every query
    // param survives; client=outlook is forced last so a forged client
    // on this legacy path cannot switch delivery mode.
    path: '/addin/connect',
    name: 'addin-connect',
    redirect: (to) => ({
      path: '/connect/platform',
      query: { ...to.query, client: 'outlook' },
    }),
  },
]
