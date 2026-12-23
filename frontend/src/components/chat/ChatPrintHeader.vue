<template>
  <header
    class="hidden print:block mb-6 pb-4 border-b border-light-border/30"
    data-testid="section-chat-print-header"
  >
    <div class="flex items-center justify-between gap-4">
      <img :src="logoSrc" :alt="config.branding.name" class="h-6 w-auto" />
      <span class="text-xs txt-secondary">{{ printedAt }}</span>
    </div>
    <h1 class="mt-4 text-2xl font-semibold txt-primary" data-testid="text-chat-print-title">
      {{ title }}
    </h1>
    <p class="mt-1 text-sm txt-secondary">
      {{ t('chat.print.messages', { count: history.messages.length }) }}
    </p>
    <p
      v-if="history.hasMoreMessages"
      class="mt-2 text-sm txt-secondary"
      data-testid="text-chat-print-partial"
    >
      {{ t('chat.print.partial') }}
    </p>
  </header>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBrandLogo } from '@/composables/useBrandLogo'
import { useDateFormat } from '@/composables/useDateFormat'
import { isDefaultChatTitle, useChatsStore } from '@/stores/chats'
import { useConfigStore } from '@/stores/config'
import { useHistoryStore } from '@/stores/history'
import { displaySessionTitle } from '@/utils/displaySessionTitle'

/** The top of a printed chat: the brand, the chat's title, when it was printed. */
const { t } = useI18n()
const config = useConfigStore()
const chats = useChatsStore()
const history = useHistoryStore()
const { formatDateTime } = useDateFormat()
// Paper is light, so the light-theme wordmark; it loads with the page.
const { logoSrc } = useBrandLogo(ref(false))

const title = computed(() => {
  const chat = chats.activeChat
  if (!chat) return t('chat.newChat')
  const raw = isDefaultChatTitle(chat.title, t('chat.newChat'))
    ? chat.firstMessagePreview || t('chat.newChat')
    : chat.title
  return displaySessionTitle(raw)
})

const printedOn = ref(new Date())
const printedAt = computed(() => formatDateTime(printedOn.value))
const stamp = () => (printedOn.value = new Date())

onMounted(() => window.addEventListener('beforeprint', stamp))
onUnmounted(() => window.removeEventListener('beforeprint', stamp))
</script>
