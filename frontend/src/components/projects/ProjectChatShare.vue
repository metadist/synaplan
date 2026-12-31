<template>
  <ProjectPopMenu v-if="chat" :label="line" testid="menu-project-chat-share">
    <template #trigger="{ open, toggle: toggleMenu }">
      <button
        type="button"
        class="icon-ghost inline-flex h-9 min-w-9 flex-shrink-0 items-center justify-center gap-1.5 rounded-lg px-2 text-xs font-medium"
        :aria-expanded="open"
        aria-haspopup="menu"
        :title="line"
        :aria-disabled="busy"
        data-testid="btn-project-chat-audience"
        @click="busy || toggleMenu()"
      >
        <component
          :is="shared ? UserGroupIcon : EyeSlashIcon"
          class="h-4 w-4 flex-shrink-0"
          aria-hidden="true"
        />
        <span class="whitespace-nowrap max-sm:sr-only">
          {{ $t(shared ? 'projects.chats.seenByAll' : 'projects.chats.seenByYou') }}
        </span>
      </button>
    </template>
    <template #default="{ close }">
      <p class="px-3 py-2 text-xs txt-secondary" role="none">{{ line }}</p>
      <button
        type="button"
        role="menuitem"
        class="dropdown-item"
        data-testid="btn-project-chat-share-toggle"
        @click="toggle(close)"
      >
        <component
          :is="shared ? EyeSlashIcon : UserGroupIcon"
          class="h-4 w-4 flex-shrink-0"
          aria-hidden="true"
        />
        {{ $t(shared ? 'projects.chats.takeBack' : 'projects.chats.share') }}
      </button>
    </template>
  </ProjectPopMenu>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { EyeSlashIcon, UserGroupIcon } from '@heroicons/vue/24/outline'
import ProjectPopMenu from './ProjectPopMenu.vue'
import { useProjectChatSharing } from '@/composables/useProjectChatSharing'
import { useProjectChatsStore } from '@/stores/projectChats'

/**
 * Beside the title of the chat a project page shows: whether the others in
 * the project see it, and changing that. Absent for a chat of somebody else
 * and while nobody else is in the project.
 */
const props = defineProps<{ projectId: string; activeId: number | null }>()
const emit = defineEmits<{
  /** Its files and what came out of it may be there for others now. */
  changed: []
}>()

const { t } = useI18n()
const store = useProjectChatsStore()
const sharing = useProjectChatSharing(() => props.projectId)

const chat = computed(() => {
  const active = store.chatsOf(props.projectId).find((item) => item.id === props.activeId)
  return active && sharing.mayShare(active) ? active : null
})
// Not `disabled`: the button would lose the focus the question gave back to it.
const busy = computed(() => sharing.busy.value !== null)
const shared = computed(() => chat.value?.shared === true)
const line = computed(() => t(shared.value ? 'projects.chats.shared' : 'projects.chats.private'))

async function toggle(close: (refocus?: boolean) => void): Promise<void> {
  // The button of the menu has the focus again before the question opens.
  close()
  if (chat.value && (await sharing.toggle(chat.value))) emit('changed')
}
</script>
