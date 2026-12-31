<template>
  <ProjectsSidebarSection
    v-if="isPhoneChrome"
    v-model:show-all="showAll"
    :limit="ROWS_BEFORE_SHOW_ALL"
    class="border-t border-black/[0.06] dark:border-white/[0.06]"
    @open="sidebarStore.closeMobileDrawer()"
  />
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import ProjectsSidebarSection from '@/components/projects/ProjectsSidebarSection.vue'
import { usePhoneChrome } from '@/composables/usePhoneChrome'
import { useAuthStore } from '@/stores/auth'
import { useProjectsStore } from '@/stores/projects'
import { useSidebarStore } from '@/stores/sidebar'

/** The chats stand underneath: more projects than this wait behind "Show all". */
const ROWS_BEFORE_SHOW_ALL = 3

/**
 * The projects in the phone menu: the section of the computer's sidebar,
 * which decides itself who sees it. The menu is in the page on a computer
 * too, only hidden, so the section is left out there.
 */
const { isPhoneChrome } = usePhoneChrome()
const authStore = useAuthStore()
const projectsStore = useProjectsStore()
const sidebarStore = useSidebarStore()
const showAll = ref(false)

watch(
  () => sidebarStore.mobileDrawerOpen,
  (open) => {
    if (!open) return
    // The menu opens the same way every time: the first projects, then the chats.
    showAll.value = false
    // A list that could not be read (no signal) is asked for again with the next look at the menu.
    if (isPhoneChrome.value && authStore.isAuthenticated) {
      if (projectsStore.loaded) void projectsStore.lookForNews()
      else void projectsStore.loadOnce()
    }
  }
)
</script>
