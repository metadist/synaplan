<template>
  <!-- One column leaves the room to the chat: the search opens with a button there. -->
  <ProjectHeader :project="project" class="!mb-2">
    <template #actions>
      <button
        v-if="chatTab"
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
        :aria-label="$t('projects.search.label')"
        :title="$t('projects.search.label')"
        :aria-expanded="searchAsked"
        data-testid="btn-project-search"
        @click="toggleSearch"
      >
        <MagnifyingGlassIcon class="h-5 w-5" aria-hidden="true" />
      </button>
      <button
        v-if="wide"
        type="button"
        class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
        :aria-label="chatLabel"
        :title="chatLabel"
        :aria-pressed="!chatShown"
        data-testid="btn-project-toggle-chat"
        @click="emit('toggleChat')"
      >
        <component
          :is="chatShown ? ChevronDoubleLeftIcon : ChevronDoubleRightIcon"
          class="h-5 w-5"
          aria-hidden="true"
        />
      </button>
    </template>
  </ProjectHeader>
  <ProjectSearch
    v-show="!chatTab || searchAsked"
    ref="search"
    :project-id="project.id"
    @open-chat="openChat"
    @open-item="(item) => emit('openItem', item.id)"
    @open-file="(fileId) => emit('openFile', fileId)"
  />
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  ChevronDoubleLeftIcon,
  ChevronDoubleRightIcon,
  MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'
import ProjectHeader from './ProjectHeader.vue'
import ProjectSearch from './ProjectSearch.vue'
import type { ProjectItem } from '@/services/api/projectsApi'

/** The head of the project's side: its name, its buttons and the search. */
const props = defineProps<{
  project: ProjectItem
  wide: boolean
  /** One column, with the chat on screen. */
  chatTab: boolean
  chatShown: boolean
}>()
const emit = defineEmits<{
  toggleChat: []
  openChat: [chatId: number, messageId?: number]
  openItem: [itemId: string]
  openFile: [fileId: number]
}>()

const { t } = useI18n()
const chatLabel = computed(() =>
  t(props.chatShown ? 'projects.panes.hideChat' : 'projects.panes.showChat')
)

const searchAsked = ref(false)
const search = ref<InstanceType<typeof ProjectSearch> | null>(null)

async function toggleSearch(): Promise<void> {
  searchAsked.value = !searchAsked.value
  await nextTick()
  if (searchAsked.value) search.value?.focus()
}

function openChat(chatId: number, messageId?: number): void {
  searchAsked.value = false
  emit('openChat', chatId, messageId)
}
</script>
