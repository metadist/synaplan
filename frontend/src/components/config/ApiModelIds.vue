<template>
  <section class="surface-card p-6" data-testid="section-api-models">
    <h2 class="text-lg font-semibold txt-primary">{{ $t('config.apiKeys.models.title') }}</h2>
    <p class="mt-2 text-sm txt-secondary leading-relaxed">
      {{ $t('config.apiKeys.models.intro') }}
    </p>

    <p v-if="loading" class="mt-4 text-sm txt-secondary" data-testid="text-api-models-loading">
      {{ $t('config.apiKeys.models.loading') }}
    </p>
    <p
      v-else-if="loadFailed"
      class="mt-4 text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="text-api-models-error"
    >
      {{ $t('config.apiKeys.models.loadError') }}
    </p>
    <p
      v-else-if="rows.length === 0"
      class="mt-4 text-sm txt-secondary"
      data-testid="text-api-models-empty"
    >
      {{ $t('config.apiKeys.models.empty') }}
    </p>
    <template v-else>
      <div class="mt-4 flex flex-col gap-3 sm:flex-row">
        <input
          v-model="query"
          type="search"
          :placeholder="$t('config.apiKeys.models.search')"
          :aria-label="$t('config.apiKeys.models.search')"
          class="w-full sm:flex-1 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="input-api-models-search"
        />
        <select
          v-model="kind"
          :aria-label="$t('config.apiKeys.models.kindFilter')"
          class="w-full sm:w-48 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="select-api-models-kind"
        >
          <option value="">{{ $t('config.apiKeys.models.allKinds') }}</option>
          <option v-for="option in kinds" :key="option" :value="option">
            {{ $t(`config.apiKeys.models.kinds.${option}`) }}
          </option>
        </select>
      </div>
      <p class="mt-3 text-xs txt-secondary" aria-live="polite" data-testid="text-api-models-count">
        {{ $t('config.apiKeys.models.count', { shown: shown.length, total: rows.length }) }}
      </p>
      <ul
        v-if="shown.length > 0"
        class="mt-2 divide-y divide-light-border/30 dark:divide-dark-border/20"
        data-testid="list-api-models"
      >
        <li
          v-for="row in shown"
          :key="row.id"
          class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center"
          data-testid="row-api-model"
        >
          <div class="min-w-0 flex-1">
            <code
              class="block font-mono text-sm txt-primary break-all"
              data-testid="text-api-model-id"
              >{{ row.id }}</code
            >
            <p class="mt-1 text-xs txt-secondary">{{ row.summary }}</p>
            <div v-if="row.flags.length > 0" class="mt-1.5 flex flex-wrap gap-1.5">
              <span
                v-for="flag in row.flags"
                :key="flag"
                class="surface-chip px-2 py-0.5 rounded-lg text-xs txt-primary"
                :data-testid="`badge-api-model-${flag}`"
                >{{ $t(`config.apiKeys.models.flags.${flag}`) }}</span
              >
            </div>
          </div>
          <button
            type="button"
            class="w-full sm:w-auto shrink-0 btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center justify-center gap-2"
            :aria-label="$t('config.apiKeys.models.copy', { id: row.id })"
            data-testid="btn-copy-api-model-id"
            @click="copyId(row.id)"
          >
            <CheckIcon v-if="copiedId === row.id" class="w-4 h-4" />
            <ClipboardDocumentIcon v-else class="w-4 h-4" />
            {{
              copiedId === row.id
                ? $t('config.apiKeys.actions.copied')
                : $t('config.apiKeys.actions.copy')
            }}
          </button>
        </li>
      </ul>
      <p v-else class="mt-3 text-sm txt-secondary" data-testid="text-api-models-no-match">
        {{ $t('config.apiKeys.models.noMatch') }}
      </p>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckIcon, ClipboardDocumentIcon } from '@heroicons/vue/24/outline'
import { useCopyText } from '@/composables/useCopyText'
import { useNotification } from '@/composables/useNotification'
import { fetchApiModelIds, type ApiModelIdsResponse } from '@/services/api/apiModelIdsApi'

type Kind = ApiModelIdsResponse['models'][number]['kind'] | 'assistant'
type Flag = 'reasoning' | 'vision' | 'tools'

interface Row {
  id: string
  kind: Kind
  summary: string
  flags: Flag[]
  haystack: string
}

const KIND_ORDER: Kind[] = [
  'chat',
  'embedding',
  'image',
  'video',
  'speech',
  'transcription',
  'assistant',
]

const { t, locale } = useI18n()
const { success, error: showError } = useNotification()
const { copiedId, copy } = useCopyText()

const loading = ref(true)
const loadFailed = ref(false)
const data = ref<ApiModelIdsResponse | null>(null)
const query = ref('')
const kind = ref<Kind | ''>('')

const compactNumber = computed(
  () => new Intl.NumberFormat(locale.value, { notation: 'compact', maximumFractionDigits: 0 })
)

const contextLabel = (tokens: number): string =>
  t('config.apiKeys.models.context', { tokens: compactNumber.value.format(tokens) })

const rows = computed<Row[]>(() => {
  if (data.value === null) return []
  const models: Row[] = data.value.models.map((model) => {
    const parts = [model.name, model.provider, t(`config.apiKeys.models.kinds.${model.kind}`)]
    if (model.contextWindow !== null) parts.push(contextLabel(model.contextWindow))
    const flags = (['reasoning', 'vision', 'tools'] as const).filter((flag) => model[flag])
    return {
      id: model.id,
      kind: model.kind,
      summary: parts.join(' · '),
      flags,
      haystack: `${model.id} ${model.name} ${model.provider}`.toLowerCase(),
    }
  })
  const assistants: Row[] = data.value.assistants.map((assistant) => ({
    id: assistant.id,
    kind: 'assistant',
    summary: `${assistant.name} · ${t('config.apiKeys.models.kinds.assistant')}`,
    flags: [],
    haystack: `${assistant.id} ${assistant.name}`.toLowerCase(),
  }))
  return [...models, ...assistants]
})

const kinds = computed<Kind[]>(() =>
  KIND_ORDER.filter((option) => rows.value.some((row) => row.kind === option))
)

const shown = computed<Row[]>(() => {
  const needle = query.value.trim().toLowerCase()
  return rows.value.filter(
    (row) =>
      (kind.value === '' || row.kind === kind.value) &&
      (needle === '' || row.haystack.includes(needle))
  )
})

const copyId = async (id: string): Promise<void> => {
  if (await copy(id, id)) {
    success(t('config.apiKeys.actions.copied'))
  } else {
    showError(t('config.apiKeys.errorCopying'))
  }
}

onMounted(async () => {
  try {
    data.value = await fetchApiModelIds()
  } catch {
    loadFailed.value = true
  } finally {
    loading.value = false
  }
})
</script>
