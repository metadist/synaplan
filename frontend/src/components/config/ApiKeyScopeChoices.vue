<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { scopesFor, type HubGrant, type ScopeChoices } from '@/components/config/apiKeyScopes'

const props = defineProps<{
  modelValue: ScopeChoices
  computeEnabled: boolean
  hubEnabled: boolean
}>()

const emit = defineEmits<{
  'update:modelValue': [value: ScopeChoices]
}>()

const { t } = useI18n()

type ToggleKey = 'api' | 'iamRead' | 'iamManage' | 'computeRun' | 'mcpServer' | 'fullAccess'

const toggles: { key: ToggleKey; label: string; testId: string; shown: () => boolean }[] = [
  {
    key: 'api',
    label: 'config.apiKeys.scopes.api',
    testId: 'checkbox-scope-api',
    shown: () => true,
  },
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
  {
    key: 'fullAccess',
    label: 'config.apiKeys.scopes.fullAccess',
    testId: 'checkbox-scope-full-access',
    shown: () => true,
  },
]

/** `*` covers every area, so the other choices are moot while it is ticked. */
const isLocked = (key: ToggleKey): boolean => key !== 'fullAccess' && props.modelValue.fullAccess

const nothingChosen = computed(() => scopesFor(props.modelValue, props.computeEnabled).length === 0)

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
        class="flex items-start gap-2 text-sm txt-primary"
        :class="isLocked(toggleItem.key) ? 'opacity-50' : 'cursor-pointer'"
      >
        <input
          :checked="props.modelValue[toggleItem.key]"
          :disabled="isLocked(toggleItem.key)"
          type="checkbox"
          class="mt-0.5 h-4 w-4 shrink-0 rounded border-light-border/30 dark:border-dark-border/20 accent-[var(--brand)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
          :data-testid="toggleItem.testId"
          @change="toggle(toggleItem.key, $event)"
        />
        {{ t(toggleItem.label) }}
      </label>
    </template>
    <p
      v-if="props.modelValue.fullAccess"
      class="text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="text-scope-full-access-warning"
    >
      {{ t('config.apiKeys.scopes.fullAccessWarning') }}
    </p>
    <p
      v-else-if="nothingChosen"
      class="text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="text-scope-none-chosen"
    >
      {{ t('config.apiKeys.scopes.noneChosen') }}
    </p>
    <div v-if="props.hubEnabled" class="flex flex-col gap-1">
      <label for="api-key-hub-grant" class="text-sm txt-primary">
        {{ t('config.apiKeys.scopes.hub') }}
      </label>
      <select
        id="api-key-hub-grant"
        :value="props.modelValue.hub"
        :disabled="props.modelValue.fullAccess"
        class="w-full sm:w-72 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50"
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
