export const I18N_NAMESPACES = [
  'core',
  'auth',
  'chat',
  'files',
  'knowledge',
  'assistants',
  'widgets',
  'admin',
  'config',
  'settings',
  'tools',
] as const

export type I18nNamespace = (typeof I18N_NAMESPACES)[number]

export const WIDGET_I18N_NAMESPACES = ['core', 'chat', 'widgets'] as const
export type WidgetI18nNamespace = (typeof WIDGET_I18N_NAMESPACES)[number]

/**
 * Sidebar / mobile-nav chrome. Loaded on every non-public route so shell
 * labels (`iam.incoming.*`, `settings.logout`, guest/auth, recent chats)
 * never render as raw keys. `core` is already implied by the loader.
 * `tools` covers the chrome-resident jobs tray + guided tours (and the media-job
 * store toasts, which can fire on any route and cannot be gated).
 * `files` covers the links under Library. A public page inside MainLayout
 * declares this list itself. `routeCoverage.spec.ts` checks both.
 */
export const CHROME_I18N_NAMESPACES = [
  'chat',
  'auth',
  'admin',
  'settings',
  'tools',
  'files',
] as const

/**
 * ExportImportPanel (`bundle.*`). The panel is shared by Preferences and
 * Operate → Config; those routes must declare this so `beforeEach` awaits it
 * before first paint.
 */
export const BUNDLE_PANEL_I18N_NAMESPACES = ['assistants'] as const

/**
 * Top-level message keys owned by each namespace file. Keys never move across
 * files without updating this map and the locale JSON together.
 *
 * `auth` also accepts a few de-only leftovers (`login`, `register`, …) that
 * predate the gated `auth.*` tree; they are not listed here because English
 * does not define them.
 */
export const NAMESPACE_KEYS: Record<I18nNamespace, readonly string[]> = {
  core: [
    'aiLiteracyCard',
    'announcements',
    'appearance',
    'biometricLock',
    'branding',
    'common',
    'cookies',
    'error',
    'forceUpdate',
    'iap',
    'impersonation',
    'loading',
    'models',
    'native',
    'nav',
    'network',
    'notFound',
    'pageTitles',
    'realtime',
    'search',
    'shared',
    'sidebar',
    'system',
    'unsavedChanges',
    'updates',
    'welcome',
    'welcomeUser',
  ],
  auth: [
    'accountDeletion',
    'adminSetup',
    'auth',
    'codeSignup',
    'forcedPasswordChange',
    'freeApi',
    'guest',
    'localAiDownload',
    'nativeServer',
    'onboarding',
    'setup',
    'setupBanner',
  ],
  chat: [
    'approvals',
    'chat',
    'chatError',
    'chatInput',
    'chatMessage',
    'chatShare',
    'chats',
    'commands',
    'companionLinks',
    'incognito',
    'knowledgeSources',
    'message',
    'messageRefs',
    'modelMix',
    'moderation',
    'processing',
    'projects',
    'promoTips',
    'research',
    'savedPrompts',
    'scrollToBottom',
    'selfAware',
    'summary',
    'taskPlan',
  ],
  files: ['fileMention', 'fileSelection', 'files', 'rag', 'storage', 'vectorStorage'],
  knowledge: ['feedback', 'memories'],
  assistants: ['assistants', 'bundle', 'templates'],
  widgets: ['liveSupport', 'widget', 'widgetSessions', 'widgets'],
  admin: [
    'admin',
    'adminModelStatus',
    'aiInfra',
    'capacity',
    'iam',
    'modules',
    'partners',
    'people',
    'platformConnect',
    'providerHelp',
    'salesPartners',
    'statistics',
  ],
  config: ['config'],
  settings: [
    'billing',
    'export',
    'externalLink',
    'limitReached',
    'marketingNews',
    'paywall',
    'profile',
    'settings',
    'subscription',
    'usageTaximeter',
  ],
  tools: [
    'aiProvider',
    'apps',
    'channels',
    'compute',
    'customTools',
    'hub',
    'jobs',
    'linkedPlatforms',
    'mail',
    'mcpServers',
    'messagesGateway',
    'plugins',
    'tools',
    'tours',
    'workflows',
  ],
}

export function isI18nNamespace(value: string): value is I18nNamespace {
  return (I18N_NAMESPACES as readonly string[]).includes(value)
}
