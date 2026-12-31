<template>
  <ul :id="listId" class="space-y-0.5" data-testid="list-sidebar-projects">
    <li
      v-for="project in rows"
      :key="project.id"
      class="group/project relative overflow-hidden rounded-lg"
    >
      <router-link
        :to="`/projects/${project.id}`"
        class="project-row-link flex items-center rounded-lg text-[15px] leading-5 truncate hover:bg-black/[0.04] dark:hover:bg-white/[0.04]"
        active-class="project-row-link-active"
        :data-testid="`link-sidebar-project-${project.id}`"
        @click="emit('open')"
      >
        <Icon
          v-if="project.pinned"
          icon="mdi:pin"
          data-testid="icon-sidebar-project-pinned"
          class="mr-1.5 h-3.5 w-3.5 flex-shrink-0 txt-secondary"
          :aria-label="$t('projects.pinned')"
          role="img"
        />
        <span
          v-if="news.unopened.has(project.id)"
          class="mr-1.5 inline-flex flex-shrink-0"
          data-testid="indicator-sidebar-project-new"
        >
          <span class="h-2 w-2 rounded-full bg-[var(--status-error)]" />
          <span class="sr-only">{{ $t('iam.incoming.new') }}</span>
        </span>
        <span class="min-w-0 flex-1">
          <span class="project-row-name block truncate">{{ project.name }}</span>
          <span
            v-if="projectOwnerName(project)"
            class="block truncate text-xs font-normal txt-secondary"
            data-testid="text-sidebar-project-from"
            >{{ $t('projects.from', { name: projectOwnerName(project) }) }}</span
          >
        </span>
      </router-link>
      <ProjectRowMenu :project="project" />
    </li>
  </ul>
  <button
    v-if="foldable"
    type="button"
    class="project-show-all flex w-full items-center rounded-lg bg-transparent text-left text-sm hover:bg-black/[0.04] focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--brand)] dark:hover:bg-white/[0.04]"
    :aria-expanded="showAll"
    :aria-controls="listId"
    data-testid="btn-sidebar-projects-show-all"
    @click="showAll = !showAll"
  >
    {{
      showAll ? $t('projects.showFewer') : $t('projects.showAll', { count: store.projects.length })
    }}
  </button>
</template>

<script setup lang="ts">
import { computed, useId } from 'vue'
import { useRoute } from 'vue-router'
import { Icon } from '@iconify/vue'
import ProjectRowMenu from '@/components/projects/ProjectRowMenu.vue'
import { useProjectNewsStore } from '@/stores/projectNews'
import { useProjectsStore } from '@/stores/projects'
import { projectOwnerName } from '@/utils/projectAccess'

/** The rows of the Projects section: the computer's sidebar and the phone menu. */
const props = defineProps<{
  /** Rows before "Show all"; without it every project has its row. */
  limit?: number
}>()

/** A project was chosen, also the one on screen, which is no navigation. */
const emit = defineEmits<{ open: [] }>()

/** The whole list is shown, not only the first rows. */
const showAll = defineModel<boolean>('showAll', { default: false })

const listId = useId()
const route = useRoute()
const store = useProjectsStore()
const news = useProjectNewsStore()

/** The first rows, every pinned project, and the project on screen. */
const firstRows = computed(() => {
  const limit = props.limit
  if (limit === undefined) return store.projects
  const onScreen = route.params.id
  const first = store.projects.filter((p, at) => at < limit || p.pinned || p.id === onScreen)
  // "Show all" takes a row of its own: it has to hide more than that one.
  return store.projects.length - first.length > 1 ? first : store.projects
})
const foldable = computed(() => firstRows.value.length < store.projects.length)
const rows = computed(() => (showAll.value ? store.projects : firstRows.value))
</script>

<style scoped>
/* Same inks as the Chats panel (its scoped classes do not reach this
   component): history-weight rows. */
.project-row-link {
  /* Room for the pin and menu buttons; on a mouse they only take it while shown. */
  padding: 0.3125rem 4rem 0.3125rem 0.375rem;
  font-weight: 400;
  color: #3b4353;
}

.project-row-link-active {
  font-weight: 500;
  color: var(--brand);
  background-color: color-mix(in srgb, var(--brand) 12%, transparent);
}

.project-show-all {
  padding: 0.3125rem 0.375rem;
  color: #3b4353;
}

@media (hover: hover) and (pointer: fine) {
  .project-row-link {
    padding-right: 0.375rem;
  }

  .group\/project:hover .project-row-link,
  .group\/project:focus-within .project-row-link {
    padding-right: 4rem;
  }
}

/* In the phone menu (same query as `.v2-phone-chrome`): rows as tall as a
   finger, in line with the menu's own rows, and nothing that waits for hover. */
@media (max-width: 767px), (max-height: 519px) {
  .project-row-link {
    min-height: 2.75rem;
  }

  .project-row-link,
  .group\/project:hover .project-row-link,
  .group\/project:focus-within .project-row-link {
    padding: 0.5rem 5.75rem 0.5rem 0.75rem;
  }

  /* Little room is left beside the two buttons: two lines tell
     "Wedding 2027" from "Wedding 2028". */
  .project-row-name {
    display: -webkit-box;
    overflow: hidden;
    white-space: normal;
    overflow-wrap: anywhere;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    line-clamp: 2;
  }

  .project-show-all {
    min-height: 2.75rem;
    padding-inline: 0.75rem;
  }
}

.dark .project-row-link,
.dark .project-show-all {
  color: #cdd1da;
}

.dark .project-row-link-active {
  color: var(--brand);
}
</style>
