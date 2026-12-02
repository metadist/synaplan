<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowsRightLeftIcon } from '@heroicons/vue/24/outline'
import PageHeader from '@/components/PageHeader.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import HubSharingList from '@/components/config/hub/HubSharingList.vue'
import HubConnectGuide from '@/components/config/hub/HubConnectGuide.vue'
import HubToolPreview from '@/components/config/hub/HubToolPreview.vue'
import { hubApi, type HubLevel, type HubService, type HubTool } from '@/services/api/hubApi'
import { useNotification } from '@/composables/useNotification'
import { isHubEnabled } from '@/composables/useHubFeature'

const { t } = useI18n()
const { push, success, error: showError } = useNotification()

const enabled = computed(() => isHubEnabled())
const services = ref<HubService[]>([])
const tools = ref<HubTool[]>([])
const loading = ref(true)
const loadFailed = ref(false)
const toolsLoading = ref(false)
const savingKeys = ref<string[]>([])

let toolsRequest = 0

/** Saves of several services each reload the preview; only the latest answer counts. */
const loadTools = async (): Promise<void> => {
  const request = ++toolsRequest
  toolsLoading.value = true
  try {
    const loaded = await hubApi.tools()
    if (request === toolsRequest) tools.value = loaded
  } catch {
    if (request === toolsRequest) showError(t('hub.preview.loadFailed'))
  } finally {
    if (request === toolsRequest) toolsLoading.value = false
  }
}

const load = async (): Promise<void> => {
  loading.value = true
  loadFailed.value = false
  try {
    services.value = await hubApi.sharing()
  } catch {
    loadFailed.value = true
  } finally {
    loading.value = false
  }
  if (!loadFailed.value) await loadTools()
}

/** Saves at once; Undo puts the earlier level back. One write per service at a time. */
const setLevel = async (service: HubService, level: HubLevel, offerUndo = true): Promise<void> => {
  const key = `${service.kind}-${service.id}`
  if (savingKeys.value.includes(key)) return
  const previous = service.level
  savingKeys.value = [...savingKeys.value, key]
  try {
    const saved = await hubApi.share(service.kind, service.id, level)
    services.value = services.value.map((row) => (`${row.kind}-${row.id}` === key ? saved : row))
  } catch {
    showError(
      t('hub.sharing.saveFailed', { name: service.name, level: t(`hub.sharing.level.${previous}`) })
    )
    return
  } finally {
    savingKeys.value = savingKeys.value.filter((saving) => saving !== key)
  }
  const message = t('hub.sharing.saved', {
    name: service.name,
    level: t(`hub.sharing.level.${level}`),
  })
  if (offerUndo) {
    push({
      type: 'success',
      message,
      duration: 8000,
      action: {
        label: t('hub.sharing.undo'),
        onClick: () => void setLevel({ ...service, level }, previous, false),
      },
    })
  } else {
    success(message)
  }
  await loadTools()
}

onMounted(() => {
  if (enabled.value) void load()
})
</script>

<template>
  <section v-if="enabled" class="space-y-4" data-testid="page-hub">
    <PageHeader :title="t('hub.title')" :subtitle="t('hub.subtitle')" />

    <section class="surface-card p-6" data-testid="section-hub-sharing">
      <h2 class="text-lg font-semibold txt-primary">{{ t('hub.sharing.title') }}</h2>
      <p class="mt-1 text-sm txt-secondary leading-relaxed">{{ t('hub.sharing.intro') }}</p>

      <p v-if="loading" class="mt-4 text-sm txt-secondary">{{ t('hub.sharing.loading') }}</p>
      <div v-else-if="loadFailed" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
        <p class="text-sm text-red-600 dark:text-red-400" data-testid="hub-load-failed">
          {{ t('hub.loadFailed') }}
        </p>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
          data-testid="btn-hub-retry"
          @click="load"
        >
          {{ t('hub.retry') }}
        </button>
      </div>
      <EmptyState
        v-else-if="services.length === 0"
        class="mt-4"
        bare
        :icon="ArrowsRightLeftIcon"
        :title="t('hub.sharing.empty')"
        :hint="t('hub.sharing.emptyHint')"
        :action-label="t('hub.sharing.addConnection')"
        to="/apps/mcp"
        test-id="hub-sharing-empty"
      />
      <HubSharingList
        v-else
        class="mt-4"
        :services="services"
        :saving-keys="savingKeys"
        @change="setLevel"
      />
    </section>

    <HubConnectGuide />

    <HubToolPreview
      v-if="!loadFailed"
      :tools="tools"
      :loading="toolsLoading"
      @refresh="loadTools"
    />
  </section>
</template>
