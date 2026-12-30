<template>
  <section
    v-if="described"
    class="surface-card rounded-xl p-5 space-y-3"
    role="status"
    data-testid="notice-described-agent"
  >
    <div class="space-y-1">
      <h2 class="txt-primary font-medium">{{ $t('assistants.described.title') }}</h2>
      <p class="txt-secondary text-sm">{{ $t('assistants.described.next') }}</p>
    </div>
    <ul v-if="described.openPoints.length > 0" class="space-y-3">
      <li
        v-for="point in described.openPoints"
        :key="point"
        class="space-y-2"
        :data-testid="`text-open-point-${point}`"
      >
        <p class="txt-primary text-sm">{{ $t(`assistants.described.point.${point}`) }}</p>
        <div
          v-if="point === 'connect_mailbox' || point === 'choose_mailbox'"
          class="flex flex-wrap gap-2"
        >
          <button
            v-if="point === 'connect_mailbox'"
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-described-connect-mailbox"
            @click="router.push('/apps/mailbox')"
          >
            {{ $t('templates.connectMail') }}
          </button>
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-described-choose-mailbox"
            @click="openMailForm"
          >
            {{ $t('assistants.triggers.chooseMailbox') }}
          </button>
        </div>
      </li>
    </ul>
  </section>
</template>

<script setup lang="ts">
import { watch } from 'vue'
import { useRouter } from 'vue-router'
import { useAgentBuilder } from '@/composables/useAgentBuilder'
import { inboundEmailHandlersApi } from '@/services/api/inboundEmailHandlersApi'

/** What became of the sentence, and what it left open, until the agent is in use. */
const router = useRouter()
const { described, openMailForm, mailboxConnected } = useAgentBuilder()

// The person comes back here from connecting one.
watch(
  () => described.value?.openPoints.includes('connect_mailbox') === true,
  async (missing) => {
    if (!missing) return
    const mailboxes = await inboundEmailHandlersApi.list().catch(() => [])
    if (mailboxes.some((mailbox) => mailbox.status === 'active')) mailboxConnected()
  },
  { immediate: true }
)
</script>
