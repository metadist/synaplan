<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ReportContentModal from '@/components/feedback/ReportContentModal.vue'
import { useNotification } from '@/composables/useNotification'
import { useAuthStore } from '@/stores/auth'
import { refreshAccessToken } from '@/services/api/httpClient'
import {
  reportErrorKey,
  submitPublicChatReport,
  type ReportReason,
} from '@/services/api/moderationApi'

/**
 * "Report this chat" on the public page of a shared chat. Anyone with the
 * link can report it; a visitor without an account may leave an address to
 * hear the decision.
 */
const props = defineProps<{ token: string }>()

const { t } = useI18n()
const notification = useNotification()
const authStore = useAuthStore()

const open = ref(false)
const submitting = ref(false)

async function submit(data: { reason: ReportReason; details: string; email: string }) {
  submitting.value = true
  try {
    // The access cookie lives minutes. Once it lapses the browser stops
    // sending it, and the report would arrive without the reporter, who was
    // never asked for an address. Renew the session first, and send nothing
    // when it cannot be renewed: the form stays open.
    if (authStore.isAuthenticated) {
      const renewed = await refreshAccessToken()
      if (!renewed.success) {
        notification.error(
          t(renewed.transient ? 'moderation.report.error' : 'moderation.report.signInAgain')
        )
        return
      }
    }
    await submitPublicChatReport(props.token, {
      reason: data.reason,
      details: data.details || null,
      email: data.email || null,
    })
    open.value = false
    const withReply = authStore.isAuthenticated || data.email !== ''
    notification.success(
      t(
        withReply ? 'moderation.report.shared.success' : 'moderation.report.shared.successAnonymous'
      )
    )
  } catch (err: unknown) {
    notification.error(t(reportErrorKey(err)))
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <button
    type="button"
    class="hover:underline rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
    data-testid="btn-shared-chat-report"
    @click="open = true"
  >
    {{ t('moderation.report.shared.link') }}
  </button>
  <ReportContentModal
    :is-open="open"
    :is-submitting="submitting"
    kind="shared_content"
    :ask-email="!authStore.isAuthenticated"
    @close="open = false"
    @submit="submit"
  />
</template>
