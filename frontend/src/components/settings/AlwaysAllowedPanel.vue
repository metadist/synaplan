<template>
  <div v-if="available" class="surface-card p-6 space-y-4" data-testid="section-always-allowed">
    <h2 class="type-section txt-primary">{{ $t('profile.alwaysAllowed.title') }}</h2>
    <p class="txt-secondary text-sm">{{ $t('profile.alwaysAllowed.description') }}</p>

    <p v-if="entries.length === 0" class="txt-secondary text-sm" data-testid="always-allowed-empty">
      {{ $t('profile.alwaysAllowed.empty') }}
    </p>
    <ul v-else class="space-y-2">
      <li
        v-for="entry in entries"
        :key="`${entry.scope}:${entry.tool}`"
        class="flex flex-wrap items-center justify-between gap-3"
        data-testid="always-allowed-entry"
      >
        <span class="min-w-0">
          <span class="txt-primary text-sm block break-words">{{ actionLabel(entry) }}</span>
          <span class="txt-secondary text-sm block break-words">{{ scopeLabel(entry) }}</span>
        </span>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
          :disabled="busy"
          :aria-label="$t('profile.alwaysAllowed.askAgainFor', { action: actionLabel(entry) })"
          data-testid="btn-always-allowed-revoke"
          @click="revoke(entry)"
        >
          {{ $t('profile.alwaysAllowed.askAgain') }}
        </button>
      </li>
    </ul>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { approvalsApi, type AlwaysAllowed } from '@/services/api/approvalsApi'

const CHAT_SCOPE = 'chat_run'

const { t, te } = useI18n()
const { success, error: showError } = useNotification()

const available = ref(false)
const busy = ref(false)
const entries = ref<AlwaysAllowed[]>([])

function actionLabel(entry: AlwaysAllowed): string {
  const key = `profile.alwaysAllowed.tool.${entry.tool.replace(/^[a-z]+:/, '')}`
  return te(key) ? t(key) : entry.tool
}

function scopeLabel(entry: AlwaysAllowed): string {
  return entry.scope === CHAT_SCOPE
    ? t('profile.alwaysAllowed.inChats')
    : t('profile.alwaysAllowed.inAgent', { name: entry.scope })
}

async function revoke(entry: AlwaysAllowed): Promise<void> {
  busy.value = true
  try {
    entries.value = await approvalsApi.revokeAlwaysAllowed(entry)
    success(t('profile.alwaysAllowed.revoked'))
  } catch {
    showError(t('profile.alwaysAllowed.revokeFailed'))
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  try {
    entries.value = await approvalsApi.alwaysAllowed()
    available.value = true
  } catch {
    // Approvals are off for this account: there is nothing to take back.
    available.value = false
  }
})
</script>
