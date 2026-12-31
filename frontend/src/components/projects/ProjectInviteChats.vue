<template>
  <div class="mt-3 text-sm" data-testid="section-project-invite-chats">
    <label v-if="state === 'offer'" class="flex cursor-pointer items-start gap-2 txt-primary">
      <input
        v-model="wanted"
        type="checkbox"
        class="checkbox-brand mt-0.5 flex-shrink-0"
        data-testid="input-project-invite-chats"
      />
      <span>
        {{ $t('iam.dialog.inviteChats.share') }}
        <span class="block txt-secondary">{{ $t('iam.dialog.inviteChats.shareHint') }}</span>
      </span>
    </label>
    <template v-else-if="state !== 'none'">
      <p class="text-red-600 dark:text-red-400" role="alert">
        {{ $t('iam.dialog.inviteChats.failed') }}
      </p>
      <button
        type="button"
        class="btn-secondary mt-2 px-4 py-2.5 text-sm font-medium"
        :disabled="state === 'sharing'"
        data-testid="btn-project-invite-chats-retry"
        @click="retry"
      >
        {{ $t('iam.dialog.inviteChats.retry') }}
      </button>
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { projectsApi } from '@/services/api/projectsApi'

/**
 * Before the first invitation to a project: whether the owner's chats so far
 * go to everybody in it as well. They are shared after the invitation went
 * out; when that fails the person can try it again here.
 */
const props = defineProps<{
  projectId: string
  /** Nobody is in the project yet. */
  first: boolean
}>()
const emit = defineEmits<{ retried: [] }>()

const { t } = useI18n()
const { error: showError, success } = useNotification()
const wanted = ref(false)
const failed = ref(false)
const sharing = ref(false)
let closed = false
onBeforeUnmount(() => {
  closed = true
})
const state = computed(() => {
  if (failed.value) return sharing.value ? 'sharing' : 'failed'
  return props.first ? 'offer' : 'none'
})

async function share(): Promise<boolean> {
  sharing.value = true
  try {
    await projectsApi.shareMyChats(props.projectId)
    failed.value = false
    success(t('iam.dialog.inviteChats.done'))
    return true
  } catch {
    failed.value = true
    // The dialog was closed meanwhile: there is no line left to say it.
    if (closed) showError(t('iam.dialog.inviteChats.failed'))
    return false
  } finally {
    sharing.value = false
  }
}

async function retry(): Promise<void> {
  if (await share()) emit('retried')
}

/** The first invitation went out. Answers whether chats were shared with it. */
async function invited(): Promise<boolean> {
  if (!wanted.value) return false
  wanted.value = false
  return share()
}

defineExpose({ invited })
</script>
