<template>
  <div
    class="absolute right-6 flex items-center gap-2 z-20"
    style="top: calc(env(safe-area-inset-top, 0px) + 1.5rem)"
  >
    <button
      class="h-9 px-3 rounded-xl icon-ghost text-xs font-medium"
      :aria-label="`${current} – ${$t('setup.switchLanguage')}`"
      :title="$t('setup.switchLanguage')"
      data-testid="btn-language-toggle"
      @click="switchLanguage"
    >
      {{ current }}
    </button>
    <button
      class="h-9 w-9 rounded-xl icon-ghost flex items-center justify-center"
      :aria-label="$t('appearance.cycle')"
      data-testid="btn-theme-toggle"
      @click="theme.cycleTheme()"
    >
      <SunIcon v-if="theme.isDark?.value" class="w-4 h-4" />
      <MoonIcon v-else class="w-4 h-4" />
    </button>
  </div>
</template>

<script setup lang="ts">
/**
 * The language and appearance buttons in the top corner of a page a visitor
 * reaches before signing in. The language button steps through the
 * languages of the app and keeps the choice for the next visit. A link that
 * named a language (`?lang=en`) is rewritten to the new one, so a reload
 * does not switch back.
 */
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { MoonIcon, SunIcon } from '@heroicons/vue/24/outline'
import { cycleLocale } from '@/i18n'
import { useTheme } from '@/composables/useTheme'

const route = useRoute()
const router = useRouter()
const { locale } = useI18n()
const theme = useTheme()

const current = computed(() => String(locale.value).toUpperCase())

async function switchLanguage(): Promise<void> {
  await cycleLocale()
  if (typeof route.query.lang === 'string' && route.query.lang !== String(locale.value)) {
    await router.replace({ query: { ...route.query, lang: String(locale.value) } })
  }
}
</script>
