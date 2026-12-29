<template>
  <button
    type="button"
    class="tool-badge"
    :class="`tool-badge--${meta.variant}`"
    :title="$t('chatInput.removeTool')"
    :aria-label="$t('chatInput.removeTool')"
    data-testid="chip-active-tool"
    @click="emit('remove')"
  >
    <Icon :icon="meta.icon" class="w-4 h-4 flex-shrink-0" />
    <span class="min-w-0 truncate font-medium leading-none">{{ $t(meta.labelKey) }}</span>
    <XMarkIcon class="tool-badge__x w-4 h-4 flex-shrink-0" />
  </button>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { Icon } from '@iconify/vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'

type Tool = 'search' | 'pic' | 'vid'

interface ToolMeta {
  variant: 'search' | 'image' | 'video'
  icon: string
  labelKey: string
}

const props = defineProps<{ tool: Tool }>()

const emit = defineEmits<{ remove: [] }>()

const toolMeta: Record<Tool, ToolMeta> = {
  search: { variant: 'search', icon: 'mdi:magnify', labelKey: 'chatInput.tools.badgeSearch' },
  pic: { variant: 'image', icon: 'mdi:image', labelKey: 'chatInput.tools.badgeImage' },
  vid: { variant: 'video', icon: 'mdi:video', labelKey: 'chatInput.tools.badgeVideo' },
}

const meta = computed(() => toolMeta[props.tool])
</script>
