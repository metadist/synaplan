<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { HubGrant, ScopeChoices } from '@/components/config/apiKeyScopes'

const props = defineProps<{
  modelValue: ScopeChoices
  computeEnabled: boolean
  hubEnabled: boolean
}>()

const emit = defineEmits<{
  'update:modelValue': [value: ScopeChoices]
}>()

const { t } = useI18n()

type ToggleKey = 'iamRead' | 'iamManage' | 'computeRun' | 'mcpServer'

const toggles: { key: ToggleKey; label: string; testId: string; shown: () => boolean }[] = [
  {
    key: 'iamRead',
    label: 'config.apiKeys.scopes.iamRead',
    testId: 'checkbox-scope-iam-read',
    shown: () => true,
  },
  {
    key: 'iamManage',
    label: 'config.apiKeys.scopes.iamManage',
    testId: 'checkbox-scope-iam-manage',
    shown: () => true,
  },
  {
    key: 'computeRun',
    label: 'config.apiKeys.scopes.computeRun',
    testId: 'checkbox-scope-compute-run',
    shown: () => props.computeEnabled,
  },
  {
    key: 'mcpServer',
    label: 'config.apiKeys.scopes.mcpServer',
    testId: 'checkbox-scope-mcp-server',
    shown: () => true,
  },
]

const hubGrants: HubGrant[] = ['none', 'read', 'write']

const toggle = (key: ToggleKey, event: Event): void => {
  emit('update:modelValue', {
    ...props.modelValue,
    [key]: (event.target as HTMLInputElement).checked,
  })
}

const setHub = (event: Event): void => {
  emit('update:modelValue', {
    ...props.modelValue,
    hub: (event.target as HTMLSelectElement).value as HubGrant,
  })
}
</script>

<template>
  <div class="flex flex-col gap-2">
    <template v-for="toggleItem in toggles" :key="toggleItem.key">
      <label
        v-if="toggleItem.shown()"
        class="flex items-start gap-2 text-sm txt-primary cursor-pointer"
      >
        <input
          :checked="props.modelValue[toggleItem.key]"
          type="checkbox"
          class="mt-0.5 h-4 w-4 shrink-0 rounded border-light-border/30 dark:border-dark-border/20 accent-[var(--brand)]"
          :data-testid="toggleItem.testId"
          @change="toggle(toggleItem.key, $event)"
        />
        {{ t(toggleItem.label) }}
      </label>
    </template>
    <div v-if="props.hubEnabled" class="flex flex-col gap-1">
      <label for="api-key-hub-grant" class="text-sm txt-primary">
        {{ t('config.apiKeys.scopes.hub') }}
      </label>
      <select
        id="api-key-hub-grant"
        :value="props.modelValue.hub"
        class="w-full sm:w-72 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="select-scope-hub"
        @change="setHub"
      >
        <option v-for="grant in hubGrants" :key="grant" :value="grant">
          {{ t(`config.apiKeys.scopes.hubGrant.${grant}`) }}
        </option>
      </select>
      <p class="text-xs txt-secondary leading-relaxed">{{ t('config.apiKeys.scopes.hubHint') }}</p>
    </div>
  </div>
</template>
