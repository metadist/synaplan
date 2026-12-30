<template>
  <div data-testid="section-template-gallery">
    <!-- Hidden, not gone, both here and below: what is typed is still there after a look around. -->
    <StartEmptyForm
      v-if="formOpened"
      v-show="startingEmpty"
      ref="emptyForm"
      @back="showList"
      @created="(agent) => emit('described', agent)"
    />
    <TemplateDetail
      v-if="selected"
      :template="selected"
      :people-count="peopleCount"
      :publish-review-required="publishReviewRequired"
      @back="showList"
      @installed="onInstalled"
    />
    <div v-show="!startingEmpty && !selected">
      <DescribeAgent
        ref="describeForm"
        v-model:creating="describing"
        @created="(agent) => emit('described', agent)"
      />
      <h2 class="txt-primary text-lg font-semibold mb-3">{{ $t('templates.readyMade') }}</h2>

      <div v-if="loading" class="surface-card rounded-xl p-12 text-center">
        <Icon icon="mdi:loading" class="w-8 h-8 animate-spin mx-auto txt-secondary" />
      </div>

      <div
        v-else-if="loadError"
        class="surface-card rounded-xl p-8 text-center space-y-4"
        data-testid="state-templates-error"
      >
        <p class="txt-primary text-sm">{{ $t('templates.loadFailed') }}</p>
        <button
          type="button"
          class="btn-primary px-4 py-2.5 text-sm font-medium"
          data-testid="btn-templates-retry"
          @click="load"
        >
          {{ $t('templates.retry') }}
        </button>
      </div>

      <template v-else>
        <div class="flex flex-wrap items-center gap-2 mb-4">
          <button
            v-for="chip in chips"
            :key="chip.id"
            type="button"
            class="px-4 py-2.5 rounded-full text-sm font-medium"
            :class="category === chip.id ? 'btn-primary' : 'btn-secondary'"
            :aria-pressed="category === chip.id"
            :data-testid="`chip-template-${chip.id}`"
            @click="category = chip.id"
          >
            {{ chip.label }}
          </button>
          <input
            v-model="search"
            type="search"
            class="ml-auto min-w-0 w-full sm:w-auto sm:min-w-[12rem] sm:flex-1 sm:max-w-xs px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            :placeholder="$t('templates.searchPlaceholder')"
            data-testid="input-template-search"
          />
        </div>

        <p
          v-if="templates.length === 0"
          class="surface-card rounded-xl p-8 text-center txt-secondary text-sm mb-4"
          data-testid="state-templates-empty"
        >
          {{ $t('templates.empty') }}
        </p>
        <p
          v-else-if="visible.length === 0"
          class="surface-card rounded-xl p-8 text-center txt-secondary text-sm mb-4"
          data-testid="state-templates-no-results"
        >
          {{ $t('templates.noResults', { query: search.trim() }) }}
        </p>

        <div v-for="group in groups" :key="group.id" class="mb-6 last:mb-0">
          <h3
            v-if="group.label"
            class="txt-primary font-medium mb-3"
            :data-testid="`heading-template-group-${group.id}`"
          >
            {{ group.label }}
          </h3>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4" data-testid="list-template-cards">
            <button
              v-for="template in group.items"
              :key="template.id"
              type="button"
              class="btn-secondary rounded-xl p-5 text-left space-y-2 focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="describing"
              :data-testid="`card-template-${template.id}`"
              @click="openTemplate($event, template)"
            >
              <h4 class="txt-primary font-medium">{{ templateTitle(template, t) }}</h4>
              <p class="txt-secondary text-sm">{{ templateSummary(template, t) }}</p>
              <p
                v-if="!template.pluginName"
                class="txt-primary text-sm"
                :data-testid="`text-template-preview-${template.id}`"
              >
                {{ templatePreview(template, t) }}
              </p>
              <p
                v-if="template.pluginName"
                class="txt-secondary text-xs"
                :data-testid="`badge-from-plugin-${template.id}`"
              >
                {{ $t('templates.fromPlugin', { name: template.pluginName }) }}
              </p>
              <p v-else class="txt-secondary text-xs">
                {{
                  (template.usedBy ?? 0) > 0
                    ? $t('templates.usedBy', { count: template.usedBy ?? 0 })
                    : $t('templates.usedByZero')
                }}
              </p>
            </button>
            <button
              v-if="group.id === 'chat'"
              type="button"
              class="btn-secondary rounded-xl p-5 text-left space-y-2 border-dashed focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="describing"
              data-testid="card-template-empty"
              @click="openForm($event)"
            >
              <h4 class="txt-primary font-medium">{{ $t('templates.startEmpty') }}</h4>
              <p class="txt-secondary text-sm">{{ $t('templates.startEmptyHint') }}</p>
            </button>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { useI18n } from 'vue-i18n'
import type { DescribedAgent } from '@/services/api/agentsApi'
import DescribeAgent from './DescribeAgent.vue'
import StartEmptyForm from './StartEmptyForm.vue'
import TemplateDetail from './TemplateDetail.vue'
import {
  agentTemplatesApi,
  templateSummary,
  templateTitle,
  type AgentTemplate,
} from '@/services/api/agentTemplatesApi'
import { templatePreview } from './templatePreview'

const emit = defineEmits<{
  installed: [id: number]
  described: [agent: DescribedAgent]
}>()

const { t } = useI18n()
const loading = ref(true)
const loadError = ref(false)
const templates = ref<AgentTemplate[]>([])
const peopleCount = ref<number | null>(null)
const publishReviewRequired = ref(false)
const search = ref('')
const category = ref('all')
const selectedId = ref<string | null>(null)
const startingEmpty = ref(false)
const formOpened = ref(false)
const emptyForm = ref<InstanceType<typeof StartEmptyForm> | null>(null)
const describeForm = ref<InstanceType<typeof DescribeAgent> | null>(null)
/** An agent is being made of the description, and its page opens when it is done. */
const describing = ref(false)
/** The card that was pressed. The way back to the list ends on it. */
let pressedCard: HTMLElement | null = null

/** What was typed for a new agent is only here, so the page asks before it goes. */
defineExpose({
  hasOwnText: () => [describeForm.value, emptyForm.value].some((form) => form?.hasOwnText()),
})

const selected = computed(
  () => templates.value.find((template) => template.id === selectedId.value) ?? null
)

const chips = computed(() => {
  const ids = [...new Set(templates.value.map((template) => template.category).filter(Boolean))]
  return [
    { id: 'all', label: t('templates.all') },
    ...ids.map((id) => ({ id: String(id), label: t(`templates.category.${id}`) })),
  ]
})

const visible = computed(() => {
  const query = search.value.trim().toLowerCase()
  return templates.value.filter((template) => {
    if (category.value !== 'all' && template.category !== category.value) return false
    if (!query) return true
    const title = templateTitle(template, t).toLowerCase()
    const summary = templateSummary(template, t).toLowerCase()
    const plugin = (template.pluginName ?? '').toLowerCase()
    const previewText = template.pluginName ? '' : templatePreview(template, t).toLowerCase()
    return (
      title.includes(query) ||
      summary.includes(query) ||
      plugin.includes(query) ||
      previewText.includes(query)
    )
  })
})

/**
 * Examples grouped by how the agent works: what runs by itself comes
 * first, then what answers in the chat. Grouping only frames the full
 * list — a category or a search shows one flat list as before.
 */
const groups = computed(() => {
  const grouped = category.value === 'all' && search.value.trim() === ''
  if (!grouped) {
    return [{ id: 'chat', label: '', items: visible.value }]
  }
  const runsByItself = visible.value.filter((template) => (template.creates?.tasks ?? 0) > 0)
  const answersInChat = visible.value.filter((template) => (template.creates?.tasks ?? 0) === 0)
  return [
    { id: 'schedule', label: t('templates.groups.schedule'), items: runsByItself },
    { id: 'chat', label: t('templates.groups.chat'), items: answersInChat },
  ].filter((group) => group.id === 'chat' || group.items.length > 0)
})

async function load(): Promise<void> {
  loading.value = true
  loadError.value = false
  try {
    const data = await agentTemplatesApi.list()
    templates.value = data.templates
    peopleCount.value = data.peopleCount
    publishReviewRequired.value = data.publishReviewRequired
  } catch {
    loadError.value = true
  } finally {
    loading.value = false
  }
}

function openTemplate(event: MouseEvent, template: AgentTemplate): void {
  pressedCard = event.currentTarget as HTMLElement
  selectedId.value = template.id ?? null
}

async function openForm(event: MouseEvent): Promise<void> {
  pressedCard = event.currentTarget as HTMLElement
  startingEmpty.value = true
  formOpened.value = true
  await nextTick()
  emptyForm.value?.focus()
}

async function showList(): Promise<void> {
  startingEmpty.value = false
  selectedId.value = null
  await nextTick()
  pressedCard?.focus()
}

function onInstalled(id: number): void {
  emit('installed', id)
}

onMounted(() => {
  void load()
})
</script>
