<template>
  <ProjectPopMenu :label="$t('projects.panes.chatsOf')" align="start" testid="menu-project-chats">
    <template #trigger="{ open, toggle }">
      <button
        type="button"
        class="icon-ghost inline-flex h-9 min-w-0 max-w-full items-center gap-1.5 rounded-lg px-2 text-sm font-medium txt-primary"
        :aria-expanded="open"
        aria-haspopup="menu"
        :title="$t('projects.panes.chatsOf')"
        data-testid="btn-project-chat-switch"
        @click="onToggle(open, toggle)"
      >
        <span class="truncate" :title="activeTitle" data-testid="text-project-chat-title">{{
          activeTitle
        }}</span>
        <ChevronDownIcon class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
      </button>
    </template>
    <template #default="{ close }">
      <button
        v-for="chat in chats"
        :key="chat.id"
        type="button"
        role="menuitemradio"
        :aria-checked="chat.id === activeId"
        class="dropdown-item"
        :data-testid="`btn-project-chat-pick-${chat.id}`"
        @click="pick(chat.id, close)"
      >
        <CheckIcon
          class="h-4 w-4 flex-shrink-0"
          :class="{ invisible: chat.id !== activeId }"
          aria-hidden="true"
        />
        <span class="min-w-0 flex-1 break-words text-left">
          {{ titleOf(chat) }}
          <span
            v-if="seenBy(chat)"
            class="block text-xs txt-secondary"
            data-testid="text-project-chat-audience"
            >{{ seenBy(chat) }}</span
          >
        </span>
      </button>
      <div class="my-1 border-t border-light-border/30 dark:border-dark-border/20" role="none" />
      <button
        type="button"
        role="menuitem"
        class="dropdown-item"
        data-testid="btn-project-chat-new"
        @click="startNew(close)"
      >
        <PlusIcon class="h-4 w-4 flex-shrink-0" aria-hidden="true" />
        {{ $t('projects.chats.new') }}
      </button>
    </template>
  </ProjectPopMenu>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckIcon, ChevronDownIcon, PlusIcon } from '@heroicons/vue/24/outline'
import ProjectPopMenu from './ProjectPopMenu.vue'
import { isDefaultChatTitle } from '@/stores/chats'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectChatAudience } from '@/composables/useProjectChatAudience'
import { displaySessionTitle } from '@/utils/displaySessionTitle'

/**
 * The title of the chat a project page shows. Behind it: the other chats of
 * the project, and a new one.
 */
const props = defineProps<{ projectId: string; activeId: number | null }>()
const emit = defineEmits<{ pick: [chatId: number]; new: [] }>()

const { t } = useI18n()
const store = useProjectChatsStore()

const seenBy = useProjectChatAudience(() => props.projectId)
const chats = computed(() => store.chatsOf(props.projectId))
const activeTitle = computed(() => {
  const active = chats.value.find((chat) => chat.id === props.activeId)
  return active ? titleOf(active) : t('chat.newChat')
})

/** A chat is named as the chat history names it. */
function titleOf(chat: { title: string }): string {
  return isDefaultChatTitle(chat.title) ? t('chat.newChat') : displaySessionTitle(chat.title)
}

/** Titles change after an answer: the list is read again when it opens. */
function onToggle(open: boolean, toggle: () => unknown): void {
  if (!open) void store.refresh(props.projectId).catch(() => undefined)
  void toggle()
}

function pick(chatId: number, close: (refocus?: boolean) => void): void {
  close()
  if (chatId !== props.activeId) emit('pick', chatId)
}

function startNew(close: (refocus?: boolean) => void): void {
  close()
  emit('new')
}
</script>
