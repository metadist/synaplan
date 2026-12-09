<template>
  <WidgetDetailView :key="widgetId" />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import WidgetDetailView from '@/views/WidgetDetailView.vue'

/**
 * One widget editor per widget id. The router reuses the route component when
 * only the id changes (another widget picked in Smart Search), and the editor
 * loads its widget once on mount, so the key swaps in a fresh editor. An
 * autosave still pending in the old one goes to the widget it was made on,
 * as when leaving the page.
 */
const route = useRoute()
const widgetId = computed(() => String(route.params.widgetId ?? ''))
</script>
