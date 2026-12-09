<script setup lang="ts">
import { onUnmounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useTour } from '@/composables/useTour'
import { useAuthStore } from '@/stores/auth'
import { resolveRouteTourId } from '@/tours'

/** Starts the route's guided tour (`meta.tour`) once per account, and ends it when its page is left. */
const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const { maybeAutoStart, endActiveTour } = useTour()

// Every view renders its own layout, so this component is replaced on a page
// change. A route watcher would be torn down first; the hook runs before that.
const removeLeaveHook = router.afterEach((to, from) => {
  if (to.path !== from.path) endActiveTour()
})
onUnmounted(removeLeaveHook)

watch(
  () => [route.meta.tour, authStore.isAuthenticated] as const,
  ([tourId]) => {
    if (typeof tourId === 'string') {
      void maybeAutoStart(resolveRouteTourId(tourId, authStore.isAuthenticated))
    }
  },
  { immediate: true }
)
</script>

<template>
  <span hidden />
</template>
