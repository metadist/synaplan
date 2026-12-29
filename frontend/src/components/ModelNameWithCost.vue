<template>
  <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
    <span class="min-w-0 break-words" :class="nameClass" data-testid="text-model-name">{{
      name
    }}</span>
    <ModelCostBadge v-if="model" :model="model" :peers="peers" :capability="capability" />
  </span>
</template>

<script setup lang="ts">
import ModelCostBadge from '@/components/ModelCostBadge.vue'
import type { AIModel } from '@/types/ai-models'

/**
 * A model's name with its cost label behind it. Models of one family differ
 * only at the end of their names ("whisper-large-v3-turbo"), so no model menu
 * cuts a name: where room is short the label moves to the next line, then the
 * name wraps.
 */
withDefaults(
  defineProps<{
    name: string
    /** The model the cost label is about; without one there is no label. */
    model?: AIModel | null
    /** The models the cost is compared with. */
    peers?: readonly AIModel[]
    capability?: string
    nameClass?: string
  }>(),
  { model: null, peers: () => [], capability: undefined, nameClass: undefined }
)
</script>
