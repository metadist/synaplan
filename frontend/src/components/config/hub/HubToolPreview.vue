<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowPathIcon } from '@heroicons/vue/24/outline'
import type { HubTool } from '@/services/api/hubApi'

const props = defineProps<{
  tools: HubTool[]
  loading: boolean
}>()

const emit = defineEmits<{
  refresh: []
}>()

const { t } = useI18n()

interface ServiceGroup {
  key: string
  name: string
  tools: HubTool[]
}

const groups = computed<ServiceGroup[]>(() => {
  const byService = new Map<string, ServiceGroup>()
  for (const tool of props.tools) {
    const key = `${tool.service.kind}-${tool.service.id}`
    const group = byService.get(key) ?? { key, name: tool.service.name, tools: [] }
    group.tools.push(tool)
    byService.set(key, group)
  }
  return [...byService.values()]
})

const classLabel = (tool: HubTool): string => t(`hub.preview.class.${tool.sideEffect}`)
const permissionLabel = (tool: HubTool): string => t(`hub.preview.permission.${tool.permission}`)
</script>

<template>
  <section class="surface-card p-6" data-testid="section-hub-preview">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
      <div class="min-w-0">
        <h2 class="text-lg font-semibold txt-primary">{{ t('hub.preview.title') }}</h2>
        <p class="mt-1 text-sm txt-secondary leading-relaxed">{{ t('hub.preview.intro') }}</p>
      </div>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center justify-center gap-2 shrink-0"
        :disabled="props.loading"
        data-testid="btn-hub-preview-refresh"
        @click="emit('refresh')"
      >
        <ArrowPathIcon class="w-4 h-4" aria-hidden="true" />
        {{ t('hub.preview.refresh') }}
      </button>
    </div>

    <p v-if="props.loading" class="mt-4 text-sm txt-secondary">{{ t('hub.preview.loading') }}</p>
    <p
      v-else-if="groups.length === 0"
      class="mt-4 text-sm txt-secondary"
      data-testid="hub-preview-empty"
    >
      {{ t('hub.preview.empty') }}
    </p>
    <div v-else class="mt-4 space-y-4">
      <div v-for="group in groups" :key="group.key" :data-testid="`hub-preview-${group.key}`">
        <h3 class="text-sm font-semibold txt-primary">{{ group.name }}</h3>
        <ul class="mt-2 space-y-2">
          <li
            v-for="tool in group.tools"
            :key="tool.name"
            class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between"
            :data-testid="`hub-preview-tool-${tool.name}`"
          >
            <code class="font-mono text-xs txt-primary break-all">{{ tool.name }}</code>
            <span class="text-xs txt-secondary">
              {{ classLabel(tool) }} · {{ permissionLabel(tool) }}
            </span>
          </li>
        </ul>
      </div>
    </div>
  </section>
</template>
