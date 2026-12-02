<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckIcon, ClipboardDocumentIcon } from '@heroicons/vue/24/outline'
import { useCopyText } from '@/composables/useCopyText'
import { useNotification } from '@/composables/useNotification'
import { publicApiOrigin } from '@/utils/publicApiEndpoints'

interface Address {
  id: 'tools' | 'call' | 'mcp'
  method: string
  url: string
}

const { t } = useI18n()
const { error: showError } = useNotification()
const { copiedId, copy } = useCopyText()

const origin = computed(() => publicApiOrigin())

const addresses = computed<Address[]>(() => [
  { id: 'tools', method: 'GET', url: `${origin.value}/api/v1/hub/tools` },
  { id: 'call', method: 'POST', url: `${origin.value}/api/v1/hub/call` },
  { id: 'mcp', method: 'MCP', url: `${origin.value}/mcp` },
])

const example = computed(
  () =>
    `curl -H "X-API-Key: sk_…" ${origin.value}/api/v1/hub/tools\n\n` +
    `curl -X POST -H "X-API-Key: sk_…" -H "Content-Type: application/json" \\\n` +
    `  -d '{"tool": "mcp__12__search", "arguments": {"query": "invoice 2026"}}' \\\n` +
    `  ${origin.value}/api/v1/hub/call`
)

const onCopy = async (id: string, text: string): Promise<void> => {
  if (!(await copy(id, text))) showError(t('hub.connect.copyFailed'))
}
</script>

<template>
  <section class="surface-card p-6" data-testid="section-hub-connect">
    <h2 class="text-lg font-semibold txt-primary">{{ t('hub.connect.title') }}</h2>
    <ol class="mt-3 space-y-2 text-sm txt-secondary leading-relaxed list-decimal list-inside">
      <li>
        <i18n-t keypath="hub.connect.step1" tag="span">
          <template #link>
            <RouterLink
              to="/apps/api"
              class="text-[var(--brand)] hover:underline font-medium"
              data-testid="link-hub-api-keys"
            >
              {{ t('hub.connect.step1Link') }}
            </RouterLink>
          </template>
        </i18n-t>
      </li>
      <li>{{ t('hub.connect.step2') }}</li>
    </ol>

    <ul class="mt-4 space-y-3">
      <li
        v-for="address in addresses"
        :key="address.id"
        class="flex flex-col gap-2 sm:flex-row sm:items-center"
      >
        <div class="min-w-0 flex-1">
          <p class="text-xs font-medium txt-secondary">{{ t(`hub.connect.${address.id}`) }}</p>
          <code
            class="mt-1 block px-3 py-2 rounded-xl surface-chip txt-primary font-mono text-sm break-all"
            :data-testid="`text-hub-url-${address.id}`"
            >{{ address.method }} {{ address.url }}</code
          >
        </div>
        <button
          type="button"
          class="w-full sm:w-auto shrink-0 btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center justify-center gap-2"
          :data-testid="`btn-copy-hub-url-${address.id}`"
          @click="onCopy(address.id, address.url)"
        >
          <CheckIcon v-if="copiedId === address.id" class="w-4 h-4" aria-hidden="true" />
          <ClipboardDocumentIcon v-else class="w-4 h-4" aria-hidden="true" />
          {{ copiedId === address.id ? t('hub.connect.copied') : t('hub.connect.copy') }}
        </button>
      </li>
    </ul>

    <div class="mt-4">
      <div class="flex items-center justify-between gap-2">
        <p class="text-xs font-medium txt-secondary">{{ t('hub.connect.example') }}</p>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2"
          data-testid="btn-copy-hub-example"
          @click="onCopy('example', example)"
        >
          <CheckIcon v-if="copiedId === 'example'" class="w-4 h-4" aria-hidden="true" />
          <ClipboardDocumentIcon v-else class="w-4 h-4" aria-hidden="true" />
          {{ copiedId === 'example' ? t('hub.connect.copied') : t('hub.connect.copy') }}
        </button>
      </div>
      <pre
        class="mt-2 px-3 py-2 rounded-xl surface-chip txt-primary font-mono text-xs whitespace-pre-wrap break-all"
        data-testid="text-hub-example"
        >{{ example }}</pre>
    </div>

    <ul class="mt-4 space-y-1 text-sm txt-secondary leading-relaxed list-disc list-inside">
      <li>{{ t('hub.connect.rules.asYou') }}</li>
      <li>{{ t('hub.connect.rules.approvals') }}</li>
      <li>{{ t('hub.connect.rules.stop') }}</li>
    </ul>
  </section>
</template>
