<template>
  <span :class="['status-pill', tierInfo.class]">
    {{ $t(tierInfo.label) }}
  </span>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { getCostTier } from '@/composables/useModelCostTier'
import type { AIModel } from '@/types/ai-models'

const props = defineProps<{
  model: AIModel
  peers: readonly AIModel[]
  capability?: string
}>()

const tierInfo = computed(() => getCostTier(props.model, props.peers, props.capability))
</script>
