import { createApp } from 'vue'
import { VueReCaptcha } from 'vue-recaptcha-v3'
// Before the router: it reads the address when its module loads.
import './utils/captureReferralClickOnLoad'
import router from './router'
import { i18n, preloadCore } from './i18n'
import { persistLanguage, type SupportedLanguage } from './i18n/shared'
// Self-hosted brand font. Imported here rather than from style.css because the
// widget inlines style.css into a shadow root, where @font-face does nothing and
// the relative asset URLs would point at the embedding site.
import '@fontsource-variable/plus-jakarta-sans/wght.css'
import '@fontsource-variable/plus-jakarta-sans/wght-italic.css'
import './style.css'
import './style-v2.css'
import './assets/markdown.css'
import './assets/print.css'
import App from './App.vue'
import { useConfigStore } from './stores/config'
import { useGlobalErrorStore } from './stores/globalError'
import { installGlobalErrorHandlers } from './utils/installGlobalErrorHandlers'
import { isNativeApp, getNativeApiBaseUrl } from './services/api/nativeRuntime'
import { setApiBaseUrl } from './services/api/httpClient'
import { loadNativeTokens } from './services/api/nativeAuth'
import { authService } from './services/authService'
import { applyBrandingTheme } from './utils/brandingTheme'
import { installDropdownPlacement } from './utils/dropdownPlacement'
import { installAppPinia } from './plugins/installAppPinia'

// Bootstrap app - load config before mounting.
// We MUST install global error handlers and mount the app even when bootstrap
// fails, otherwise the user is left staring at a blank page with no recovery
// affordance. Errors raised here are pushed into the globalError store so the
// already-mounted ErrorBoundary can render the inline ErrorView immediately.
;(async () => {
  const app = createApp(App)

  // Pinia before the first await, so a hot update cannot run setup with no instance.
  installAppPinia(app)

  // Core strings must load before first paint, but a chunk failure (broken
  // deploy, offline) must not blank-page the app: record it and keep mounting
  // so the ErrorBoundary can render the inline ErrorView (same pattern as the
  // config.init failure below).
  let preloadError: unknown = null
  try {
    await preloadCore()
  } catch (err) {
    console.error('Bootstrap failed: preloadCore() threw', err)
    preloadError = err
  }
  persistLanguage(i18n.global.locale.value as SupportedLanguage)

  app.use(router)
  app.use(i18n)

  // Pinia is now installed → safe to wire global handlers that depend on stores.
  installGlobalErrorHandlers(app)

  // Native shell runs cross-origin (capacitor://localhost). Point the API client
  // at the real backend BEFORE the first request (config.init) — otherwise every
  // call would resolve against the WebView's own localhost origin and fail.
  if (isNativeApp()) {
    setApiBaseUrl(getNativeApiBaseUrl())
    // Restore Bearer tokens from secure storage (Keychain/Keystore) before the
    // first authenticated request so a restarted app keeps its session.
    await loadNativeTokens()
  }
  authService.lookAheadForSession()

  const config = useConfigStore()

  if (preloadError !== null) {
    useGlobalErrorStore().setError({
      message:
        preloadError instanceof Error ? preloadError.message : 'Failed to load language files',
      reason: 'unknown',
      source: 'bootstrap:preloadCore',
      stack: preloadError instanceof Error ? (preloadError.stack ?? '') : '',
    })
  }

  try {
    await config.init()
  } catch (err) {
    console.error('Bootstrap failed: config.init() threw', err)
    useGlobalErrorStore().setError({
      message: err instanceof Error ? err.message : 'Failed to load runtime configuration',
      reason: 'unknown',
      source: 'bootstrap:config.init',
      stack: err instanceof Error ? (err.stack ?? '') : '',
    })
  }

  // MOBILE-APP SEAM (Epic 4): apply white-label color/font from runtime branding
  // config. No-op for the default brand; re-runs when the app switches servers.
  applyBrandingTheme()

  const recaptchaEnabled = config.recaptcha.enabled
  const recaptchaSiteKey = config.recaptcha.siteKey

  if (recaptchaEnabled && recaptchaSiteKey) {
    app.use(VueReCaptcha, {
      siteKey: recaptchaSiteKey,
      loaderOptions: {
        autoHideBadge: false,
        explicitRenderParameters: {
          badge: 'bottomright',
        },
      },
    })
    console.debug('reCAPTCHA v3 enabled')

    const style = document.createElement('style')
    style.id = 'recaptcha-badge-control'
    style.textContent = `
    .grecaptcha-badge {
      visibility: hidden !important;
      opacity: 0 !important;
      transition: opacity 0.3s ease !important;
    }
    .grecaptcha-badge.visible {
      visibility: visible !important;
      opacity: 1 !important;
    }
  `
    document.head.appendChild(style)
  } else {
    console.debug('reCAPTCHA v3 disabled (not configured on backend)')
  }

  app.mount('#app')
  installDropdownPlacement()
})()
