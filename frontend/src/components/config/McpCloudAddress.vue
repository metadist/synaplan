<script setup lang="ts">
/**
 * The paired cloud's MCP address on Manage → Connections → MCP Servers.
 * A non-empty PLATFORM_LINKS_OIDC_CLOUD_MCP_URL pins it. Otherwise an
 * administrator saves it here, and the next call uses it with no restart.
 */
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { getConfigValues, updateConfigValue } from '@/services/api/adminConfigApi'
import { useNotification } from '@/composables/useNotification'
import { useAuthStore } from '@/stores/auth'

const KEY = 'PLATFORM_LINKS_OIDC_CLOUD_MCP_URL'

const { t } = useI18n()
const { success, error } = useNotification()
const authStore = useAuthStore()
const isAdmin = computed(() => authStore.isAdmin)

const address = ref('')
const effective = ref('')
const pinned = ref(false)
const visible = ref(false)
const saving = ref(false)

const load = async () => {
  if (!isAdmin.value) {
    visible.value = false
    return
  }
  try {
    const row = (await getConfigValues())[KEY]
    if (!row) {
      visible.value = false
      return
    }
    visible.value = true
    pinned.value = row.envOverride === true
    effective.value = row.effectiveValue || row.value || ''
    address.value = row.value || ''
  } catch {
    visible.value = false
  }
}

const save = async () => {
  saving.value = true
  const next = address.value.trim()
  try {
    const result = await updateConfigValue(KEY, next)
    if (!result.success) {
      throw new Error(result.error || t('mcpServers.cloudUrlSaveFailed'))
    }
    success(next ? t('mcpServers.cloudUrlSaved') : t('mcpServers.cloudUrlCleared'))
    await load()
  } catch (err) {
    error(err instanceof Error && err.message ? err.message : t('mcpServers.cloudUrlSaveFailed'))
  } finally {
    saving.value = false
  }
}

onMounted(() => {
  void load()
})
</script>

<template>
  <div v-if="isAdmin && visible" class="mt-4" data-testid="mcp-cloud-url">
    <p class="text-sm font-semibold txt-primary">{{ $t('mcpServers.cloudUrlTitle') }}</p>
    <p class="text-sm txt-secondary mt-0.5 leading-relaxed">{{ $t('mcpServers.cloudUrlHelp') }}</p>
    <template v-if="pinned">
      <p class="text-sm txt-secondary mt-2" data-testid="mcp-cloud-url-env">
        {{ $t('mcpServers.cloudUrlEnv', { name: 'PLATFORM_LINKS_OIDC_CLOUD_MCP_URL' }) }}
      </p>
      <p class="mt-2 text-sm font-mono txt-primary break-all" data-testid="mcp-cloud-url-value">
        {{ effective }}
      </p>
    </template>
    <form
      v-else
      class="mt-3 flex flex-col sm:flex-row gap-2"
      data-testid="mcp-cloud-url-form"
      @submit.prevent="save"
    >
      <input
        v-model="address"
        type="text"
        autocomplete="off"
        spellcheck="false"
        class="flex-1 min-w-0 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm"
        :placeholder="$t('mcpServers.cloudUrlPlaceholder')"
        data-testid="mcp-cloud-url-input"
      />
      <button
        type="submit"
        class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
        :disabled="saving"
        data-testid="btn-mcp-cloud-url-save"
      >
        {{ saving ? $t('common.saving') : $t('mcpServers.cloudUrlSave') }}
      </button>
    </form>
  </div>
</template>
