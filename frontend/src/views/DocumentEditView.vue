<template>
  <!-- Another file is another editor: its access, its changes and its guards are its own. -->
  <DocumentEditor :key="fileId" :file-id="fileId" />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import DocumentEditor from '@/components/files/DocumentEditor.vue'

const route = useRoute()
const fileId = computed(() => Number(route.params.id))
</script>
