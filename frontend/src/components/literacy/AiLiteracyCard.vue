<template>
  <div
    v-if="due"
    class="fixed left-[calc(1rem+var(--edge-bar-left))] right-[calc(1rem+var(--edge-bar-right))] z-40 mx-auto max-w-lg surface-card border border-light-border/30 dark:border-dark-border/20 rounded-xl p-4 shadow-lg space-y-3"
    style="
      bottom: calc(1rem + env(safe-area-inset-bottom, 0px) + var(--keyboard-inset-height, 0px));
    "
    data-testid="card-ai-literacy"
    role="dialog"
    aria-labelledby="ai-literacy-ask"
  >
    <p id="ai-literacy-ask" class="text-sm txt-primary">{{ t('aiLiteracyCard.ask') }}</p>
    <div class="flex flex-wrap gap-2">
      <button
        type="button"
        class="btn-primary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-literacy-read"
        @click="readNow"
      >
        {{ t('aiLiteracyCard.read') }}
      </button>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-literacy-remind"
        @click="remind"
      >
        {{ t('aiLiteracyCard.remind') }}
      </button>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { myAiLiteracy, remindAiLiteracy } from '@/services/api/aiLiteracyApi'

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const due = ref(false)
let loadVersion = 0

watch(
  () => (auth.isAuthenticated ? (auth.user?.id ?? 'authenticated') : null),
  async (principal) => {
    const token = ++loadVersion
    due.value = false
    if (principal == null) {
      return
    }
    try {
      const status = await myAiLiteracy()
      if (token === loadVersion) {
        due.value = status.due
      }
    } catch {
      if (token === loadVersion) {
        due.value = false
      }
    }
  },
  { immediate: true }
)

function readNow(): void {
  due.value = false
  void router.push({ name: 'using-ai-well' })
}

async function remind(): Promise<void> {
  due.value = false
  try {
    await remindAiLiteracy()
  } catch {
    due.value = false
  }
}
</script>
