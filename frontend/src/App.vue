<template>
  <div class="min-h-screen bg-app txt-primary text-[16px] leading-6" :data-build="buildInfo">
    <!--
      Impersonation indicator sits ABOVE the ErrorBoundary on purpose: the
      admin must always be able to exit impersonation, even if the
      underlying route throws and the boundary swaps in ErrorView. The
      indicator itself is layout-neutral (a fixed inset ring + a fixed
      floating pill), so it does not push the navbar or any other content
      down — the page stays scroll-free.
    -->
    <AmbientBackground />
    <ImpersonationBanner />
    <OfflineBanner />
    <ErrorBoundary>
      <Suspense>
        <template #default>
          <router-view />
        </template>
        <template #fallback>
          <LoadingView />
        </template>
      </Suspense>
    </ErrorBoundary>
    <NotificationContainer />
    <Dialog />
    <ProjectExportDialog />
    <SmartSearchPalette v-if="authStore.isAuthenticated" :key="authStore.user?.id" />
    <AnnouncementModal />
    <AiLiteracyCard />
    <CookieConsent @consent="handleCookieConsent" />
    <BiometricLockScreen />
    <ForceUpdateScreen />
  </div>
</template>

<script setup lang="ts">
import { watch, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useTheme } from './composables/useTheme'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { brandName } from '@/router'
import AmbientBackground from '@/components/AmbientBackground.vue'
import NotificationContainer from '@/components/NotificationContainer.vue'
import Dialog from '@/components/Dialog.vue'
import ProjectExportDialog from '@/components/projects/ProjectExportDialog.vue'
import SmartSearchPalette from '@/components/search/SmartSearchPalette.vue'
import { ensureAccountTimezone, resetAccountTimezone } from '@/composables/useAccountTimezone'
import { clearSearchRecents } from '@/composables/search/useSearchRecents'
import ErrorBoundary from '@/components/ErrorBoundary.vue'
import AnnouncementModal from '@/components/AnnouncementModal.vue'
import AiLiteracyCard from '@/components/literacy/AiLiteracyCard.vue'
import ImpersonationBanner from '@/components/ImpersonationBanner.vue'
import OfflineBanner from '@/components/OfflineBanner.vue'
import BiometricLockScreen from '@/components/BiometricLockScreen.vue'
import ForceUpdateScreen from '@/components/ForceUpdateScreen.vue'
import LoadingView from '@/views/LoadingView.vue'
import CookieConsent from '@/components/CookieConsent.vue'
import { useGoogleTag } from '@/composables/useGoogleTag'
import { initNativeLifecycle } from '@/services/nativeLifecycle'
import { initOtaUpdates } from '@/services/otaUpdates'
import { initBiometricLock } from '@/composables/useBiometricLock'
import { initNativeStatusBar } from '@/services/nativeStatusBar'
import { initNativeBackButton } from '@/services/nativeBackButton'
import { initKeyboardDismiss } from '@/services/keyboardDismiss'
import { useKeyboardScrollUndo } from '@/composables/useKeyboardScrollUndo'
import { initKeyboardFollow } from '@/services/keyboardFollow'
import { initKeyboardScrollAssist } from '@/services/keyboardScrollAssist'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { initNativeShortcuts } from '@/services/api/nativeShortcuts'
import type { CookieConsent as CookieConsentType } from '@/composables/useCookieConsent'

useTheme()

// The native shell uses Capgo as the single web-asset version authority. A
// service worker inside the WebView could serve stale files across an OTA
// activation and defeat Capgo's health check/rollback guarantees.
if (!isNativeApp() && 'serviceWorker' in navigator) {
  // The new global unhandledrejection handler (installGlobalErrorHandlers)
  // would otherwise turn a missing /sw.js or a registration failure into a
  // full-screen ErrorView for end users. SW failures are non-fatal — log
  // and continue.
  navigator.serviceWorker.register('/sw.js').catch((err: unknown) => {
    console.error('Service worker registration failed:', err)
  })
}

const { injectGoogleTag, trackPageView } = useGoogleTag()

const handleCookieConsent = (consent: CookieConsentType) => {
  if (consent.analytics) {
    injectGoogleTag()
    // Track initial page view if just consented
    setTimeout(() => {
      trackPageView(route.path)
    }, 500)
  }
}

// Build info for debugging (visible in HTML source as comment)
const configStore = useConfigStore()
const buildInfo = computed(() => {
  const b = configStore.build
  return `v${b.version} @ ${b.ip}`
})

// SECURITY: Clean up any legacy localStorage entries from before cookie-based auth
// These should NEVER exist - if they do, they're from old code and must be removed
const legacyKeys = ['auth_token', 'auth_user', 'refresh_token', 'dev-token']
legacyKeys.forEach((key) => {
  if (localStorage.getItem(key)) {
    console.warn(`🧹 Removing legacy localStorage key: ${key}`)
    localStorage.removeItem(key)
  }
})

// Initialize auth state on app start (validates cookies via /me endpoint).
// We deliberately do not await — render must not block on the /me round-trip.
// A .catch() guard turns the otherwise-silent rejection into a console error;
// the global unhandledrejection listener (installGlobalErrorHandlers) would
// also pick it up, but the explicit catch keeps the message context-rich.
const authStore = useAuthStore()
authStore.checkAuth().catch((err: unknown) => {
  console.error('Initial auth check failed:', err)
})

// Signing out leaves no search trail (recent titles and routes) on the device.
watch(
  () => authStore.user?.id,
  (current, previous) => {
    if (current == null && previous != null) {
      clearSearchRecents(previous)
    }
  }
)

// Fill an empty profile time zone from this device once per signed-in user.
// Fire-and-forget: a failure must not block the page, and the next action retries.
// Signing out drops the cached zone, so the same account reads its profile again.
watch(
  () => authStore.user?.id,
  (current) => {
    if (current == null) {
      resetAccountTimezone()
      return
    }
    void ensureAccountTimezone()
  },
  { immediate: true }
)

// Native shell only: on resume from background, re-validate the session and
// reconnect realtime (Epic 7.2). No-op on web.
void initNativeLifecycle()

// Native shell only: confirm the active OTA bundle booted OK so Capgo does not
// roll it back (Epic 8.1). No-op on web. Fire-and-forget — must not block render.
void initOtaUpdates()

// Native shell only: optional biometric app lock (Epic 7.2). No-op on web or
// when the user hasn't enabled it.
void initBiometricLock()

// Native shell only: keep the OS status bar themed with the app (Epic 9.5) and
// give Android a sane hardware back-button behavior. Both no-op on web.
void initNativeStatusBar()
void initNativeBackButton()
// Soft keyboard in the native shell (Keyboard.resize:'none', the WebView does
// not shrink): the shell reports the keyboard's overlap frame by frame while a
// field is focused and the content column shrinks by it (style.css); the
// scroll assist then keeps the focused field where the user tapped it. Both
// no-op on web. Tap-outside-to-dismiss runs everywhere, on every page.
initKeyboardScrollAssist()
initKeyboardFollow()
initKeyboardDismiss()

// Safari on an iPhone scrolls the page to a focused field and leaves that scroll
// on top of the page that has already shrunk above the keyboard.
useKeyboardScrollUndo()

// MOBILE-APP SEAM: iOS Shortcuts that need the composer (dictate / photo)
// navigate to chat. The pending action itself is consumed in ChatView once
// the input is mounted. No-op on web / when the bridge is absent.
const router = useRouter()
initNativeShortcuts(() => {
  if ('chat' !== String(router.currentRoute.value.name ?? '')) {
    void router.push({ name: 'chat' })
  }
})

// Update page title when language changes
const route = useRoute()
const { t, locale } = useI18n()

watch(locale, () => {
  const titleKey = route.meta.titleKey as string | undefined
  if (titleKey) {
    const pageTitle = t(titleKey)
    // MOBILE-APP SEAM (Epic 4): document title uses the runtime brand name
    // (falls back to 'Synaplan' before config loads).
    document.title = `${pageTitle} | ${brandName()}`
  }
})

// Track page views when route changes
watch(
  () => route.path,
  (newPath) => {
    // Use setTimeout to ensure document.title has been updated by the router
    setTimeout(() => {
      trackPageView(newPath)
    }, 100)
  },
  { immediate: true }
)

// Google reCAPTCHA v3 Badge visibility control
// Only show badge on auth-related pages (login, register)
// Hide everywhere else for better UX (v3 works invisibly in background)

// Auth routes where reCAPTCHA badge should be visible
const authRoutes = ['login', 'register']

function updateRecaptchaBadgeVisibility() {
  const badge = document.querySelector('.grecaptcha-badge') as HTMLElement | null
  if (!badge) return

  const isAuthRoute = route.name ? authRoutes.includes(route.name.toString()) : false

  // Use CSS class instead of inline style to work with !important rules
  if (isAuthRoute) {
    badge.classList.add('visible')
  } else {
    badge.classList.remove('visible')
  }
}

// Watch route changes to show/hide badge
watch(() => route.name, updateRecaptchaBadgeVisibility, { immediate: true })

// Also watch for DOM changes in case badge loads after initial check
// (reCAPTCHA script loads asynchronously)
const observer = new MutationObserver((mutations) => {
  // Only check if a grecaptcha-badge was added
  const badgeAdded = mutations.some((mutation) => {
    return Array.from(mutation.addedNodes).some((node) => {
      if (node instanceof HTMLElement) {
        return (
          node.classList?.contains('grecaptcha-badge') || node.querySelector?.('.grecaptcha-badge')
        )
      }
      return false
    })
  })

  if (badgeAdded) {
    updateRecaptchaBadgeVisibility()
  }
})
observer.observe(document.body, { childList: true, subtree: true })
</script>
