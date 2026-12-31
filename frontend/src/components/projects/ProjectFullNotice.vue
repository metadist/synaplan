<template>
  <div class="my-3 flex justify-center px-4">
    <p
      class="flex max-w-xl items-start gap-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2 text-sm txt-secondary"
      role="status"
      data-testid="project-full-notice"
    >
      <InformationCircleIcon class="mt-0.5 h-5 w-5 flex-shrink-0" aria-hidden="true" />
      <span class="min-w-0">
        {{ $t('projects.composer.projectFull') }}
        <router-link
          v-if="projectId && mayMakeRoom"
          :to="projectFilesLink(projectId)"
          class="txt-brand underline underline-offset-2"
          data-testid="link-project-full-files"
        >
          {{ $t('projects.composer.projectFullOpen') }}
        </router-link>
      </span>
    </p>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { InformationCircleIcon } from '@heroicons/vue/24/outline'
import { useChatsStore } from '@/stores/chats'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'
import { ownsProject } from '@/utils/projectAccess'
import { projectFilesLink } from '@/utils/projectLinks'

/**
 * The one line a project chat shows when a file found the project full: the
 * file stays in the chat and is not in the project. The server marks one
 * message per chat, so the line appears once, under that message. Its link
 * leads to the project's files, where room is made.
 */
const chats = useChatsStore()
const projectChats = useProjectChatsStore()
const projects = useProjectsStore()

const projectId = computed(() =>
  chats.activeChatId == null ? undefined : projectChats.projectIdOfChat.get(chats.activeChatId)
)
/** Files are removed by the owner: the link would lead a member to a list they can only read. */
const mayMakeRoom = computed(() => {
  const project = projects.projectOfChat(chats.activeChatId)
  return project === undefined || ownsProject(project)
})
</script>
