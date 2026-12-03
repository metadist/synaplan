<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { HubLevel, HubService } from '@/services/api/hubApi'

const props = defineProps<{
  services: HubService[]
  /** `kind-id` of every service whose level is being saved. */
  savingKeys: string[]
}>()

const emit = defineEmits<{
  change: [service: HubService, level: HubLevel]
}>()

const { t } = useI18n()
const levels: HubLevel[] = ['off', 'read', 'all']

const keyOf = (service: HubService): string => `${service.kind}-${service.id}`

const detail = (service: HubService): string => {
  if (service.note !== null) return t(`hub.sharing.note.${service.note}`)
  if (service.tools === null) return t('hub.sharing.toolsUnknown')
  return t('hub.sharing.tools', { count: service.tools }, service.tools)
}

const onSelect = (service: HubService, event: Event): void => {
  const level = (event.target as HTMLSelectElement).value as HubLevel
  if (level !== service.level) emit('change', service, level)
}
</script>

<template>
  <ul class="space-y-3" data-testid="hub-sharing-list">
    <li
      v-for="service in props.services"
      :key="keyOf(service)"
      class="surface-card p-4 flex flex-col sm:flex-row sm:items-center gap-3"
      :data-testid="`hub-service-${keyOf(service)}`"
    >
      <div class="min-w-0 flex-1">
        <p class="font-medium txt-primary break-words">{{ service.name }}</p>
        <p class="text-xs txt-secondary">
          {{
            service.kind === 'mcp'
              ? t('hub.sharing.kindConnection')
              : t('hub.sharing.kindCustomTool')
          }}
          · {{ detail(service) }}
        </p>
        <p
          v-if="service.shareable"
          class="mt-1 text-xs txt-secondary"
          :data-testid="`hub-consequence-${keyOf(service)}`"
        >
          {{ t(`hub.sharing.consequence.${service.level}`) }}
        </p>
      </div>
      <label :for="`hub-level-${keyOf(service)}`" class="sr-only">
        {{ t('hub.sharing.levelLabel', { name: service.name }) }}
      </label>
      <select
        :id="`hub-level-${keyOf(service)}`"
        :value="service.level"
        :disabled="!service.shareable || props.savingKeys.includes(keyOf(service))"
        class="w-full sm:w-56 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50 disabled:cursor-not-allowed"
        :data-testid="`hub-level-${keyOf(service)}`"
        @change="onSelect(service, $event)"
      >
        <option v-for="level in levels" :key="level" :value="level">
          {{ t(`hub.sharing.level.${level}`) }}
        </option>
      </select>
    </li>
  </ul>
</template>
