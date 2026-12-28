<template>
  <div
    v-if="signedIn && store.loaded && store.available"
    class="projects-section mt-5"
    data-testid="section-sidebar-projects"
  >
    <div class="group/section relative">
      <button
        type="button"
        :class="toggleClass"
        :aria-expanded="expanded"
        :aria-controls="listId"
        data-testid="btn-sidebar-projects-toggle"
        @click="expanded = !expanded"
      >
        <FolderIcon class="h-4 w-4 flex-shrink-0 txt-secondary" aria-hidden="true" />
        {{ $t('projects.title') }}
        <span
          class="status-pill status-pill--info"
          :title="$t('projects.betaHint')"
          data-testid="badge-sidebar-projects-beta"
        >
          {{ $t('projects.beta') }}
        </span>
        <ChevronDownIcon :class="chevronClass" aria-hidden="true" />
      </button>
      <button
        type="button"
        class="project-new-btn absolute right-3 top-1/2 z-10 inline-flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded-md txt-secondary hover:text-[var(--txt-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] pointer-events-none opacity-0 transition-opacity focus-visible:pointer-events-auto focus-visible:opacity-100 group-hover/section:pointer-events-auto group-hover/section:opacity-100"
        :title="$t('projects.new')"
        :aria-label="$t('projects.new')"
        data-testid="btn-sidebar-project-new"
        @click="createProject"
      >
        <PlusIcon class="h-4 w-4" aria-hidden="true" />
      </button>
    </div>
    <div v-show="expanded" :id="listId" class="projects-section-body px-2">
      <p
        v-if="store.loaded && store.projects.length === 0"
        class="sidebar-empty-hint px-3 py-2 text-sm"
        data-testid="text-sidebar-projects-empty"
      >
        {{ $t('projects.sidebarEmpty') }}
      </p>
      <ul v-else class="space-y-0.5" data-testid="list-sidebar-projects">
        <li
          v-for="project in store.projects"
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
            <span class="truncate">{{ project.name }}</span>
          </router-link>
          <ProjectRowMenu :project="project" />
        </li>
      </ul>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { ChevronDownIcon, FolderIcon, PlusIcon } from '@heroicons/vue/24/outline'
import { Icon } from '@iconify/vue'
import ProjectRowMenu from '@/components/projects/ProjectRowMenu.vue'
import { useProjectsStore } from '@/stores/projects'
import { useAuthStore } from '@/stores/auth'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'

const EXPANDED_KEY = 'sidebar-projects-expanded'
const NAME_MAX = 120

/** A project was chosen, also the one on screen, which is no navigation. */
const emit = defineEmits<{ open: [] }>()

/** The computer's sidebar and the phone menu can both be in the page. */
const listId = useId()

const { t } = useI18n()
const router = useRouter()
const store = useProjectsStore()
const auth = useAuthStore()
/** Guests have no projects; asking would only earn a 401. */
const signedIn = computed(() => auth.isAuthenticated)
const { prompt } = useDialog()
const { error: showError } = useNotification()

function readExpanded(): boolean {
  try {
    return localStorage.getItem(EXPANDED_KEY) !== 'false'
  } catch {
    return true
  }
}

const expanded = ref(readExpanded())
watch(expanded, (open) => {
  try {
    localStorage.setItem(EXPANDED_KEY, String(open))
  } catch {
    // Storage can be blocked; the section still toggles for this visit.
  }
})

const toggleClass =
  'sidebar-section-label project-section-toggle mb-0.5 flex w-full items-center gap-1.5 bg-transparent px-4 py-1 text-left text-[15px] font-semibold hover:bg-transparent focus:bg-transparent focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--brand)]'

const chevronClass = computed(() =>
  expanded.value
    ? 'project-section-chevron h-3.5 w-3.5 flex-shrink-0 opacity-0 group-hover/section:opacity-100 transition-opacity'
    : 'h-3.5 w-3.5 flex-shrink-0 -rotate-90 opacity-100'
)

async function createProject(): Promise<void> {
  const name = await prompt({
    title: t('projects.new'),
    message: t('projects.newMessage'),
    placeholder: t('projects.namePlaceholder'),
    confirmText: t('projects.create'),
    cancelText: t('common.cancel'),
  })
  const trimmed = name?.trim().slice(0, NAME_MAX)
  if (!trimmed) return
  try {
    const project = await store.create(trimmed)
    await router.push(`/projects/${project.id}`)
  } catch {
    showError(t('projects.createFailed'))
  }
}

// Also after the store was emptied for another account, which leaves
// `loaded` false while the person stays signed in.
watch(
  [signedIn, () => store.loaded],
  ([yes, loaded]) => {
    if (yes && !loaded) void store.loadOnce()
  },
  { immediate: true }
)
</script>

<style scoped>
/* Same inks as the Chats panel (its scoped classes do not reach this
   component): section label, empty hint and history-weight rows. */
.sidebar-section-label {
  color: #2d3545;
}

.sidebar-empty-hint {
  color: #293141;
}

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

/* Without hover (touch) the plus would never appear, and no project could be created. */
@media (hover: none) {
  .project-new-btn {
    pointer-events: auto;
    opacity: 1;
  }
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
  .projects-section {
    margin-top: 1rem;
    padding-top: 0.5rem;
  }

  .projects-section-body {
    padding-inline: 0;
  }

  .project-section-toggle {
    min-height: 2.75rem;
    padding: 0.5rem 3rem 0.5rem 0.75rem;
  }

  .project-section-chevron {
    opacity: 1;
  }

  .project-new-btn {
    right: 0;
    width: 2.75rem;
    height: 2.75rem;
    pointer-events: auto;
    opacity: 1;
  }

  .project-row-link {
    min-height: 2.75rem;
  }

  .project-row-link,
  .group\/project:hover .project-row-link,
  .group\/project:focus-within .project-row-link {
    padding: 0.5rem 5.75rem 0.5rem 0.75rem;
  }
}

.dark .sidebar-section-label {
  color: #b0b7c4;
}

.dark .sidebar-empty-hint {
  color: #a7afbe;
}

.dark .project-row-link {
  color: #cdd1da;
}

.dark .project-row-link-active {
  color: var(--brand);
}
</style>
