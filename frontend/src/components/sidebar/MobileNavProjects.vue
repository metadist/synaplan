<template>
  <ProjectsSidebarSection
    v-if="isPhoneChrome"
    class="border-t border-black/[0.06] dark:border-white/[0.06]"
    @open="sidebarStore.closeMobileDrawer()"
  />
</template>

<script setup lang="ts">
import { watch } from 'vue'
import ProjectsSidebarSection from '@/components/projects/ProjectsSidebarSection.vue'
import { usePhoneChrome } from '@/composables/usePhoneChrome'
import { useAuthStore } from '@/stores/auth'
import { useProjectsStore } from '@/stores/projects'
import { useSidebarStore } from '@/stores/sidebar'

/**
 * The projects in the phone menu: the section of the computer's sidebar,
 * which decides itself who sees it. The menu is in the page on a computer
 * too, only hidden, so the section is left out there.
 */
const { isPhoneChrome } = usePhoneChrome()
const authStore = useAuthStore()
const projectsStore = useProjectsStore()
const sidebarStore = useSidebarStore()

// A list that could not be read (no signal) is asked for again with the next look at the menu.
watch(
  () => sidebarStore.mobileDrawerOpen,
  (open) => {
    if (open && isPhoneChrome.value && authStore.isAuthenticated) void projectsStore.loadOnce()
  }
)
</script>
