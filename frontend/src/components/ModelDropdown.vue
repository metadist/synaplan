<template>
  <!-- Down to its icons the button gives no more room away; the project name beside it does. -->
  <div
    ref="dropdownRef"
    :class="['relative max-w-full', collapseName ? 'flex-shrink-0' : 'min-w-0']"
    data-testid="comp-model-dropdown"
  >
    <button
      ref="triggerRef"
      type="button"
      :class="['pill h-11 min-w-0 max-w-full overflow-hidden px-2.5', isOpen && 'pill--active']"
      :aria-label="ariaLabel"
      :title="ariaLabel"
      :aria-haspopup="guest ? undefined : 'listbox'"
      :aria-controls="isOpen ? panelId : undefined"
      :aria-expanded="guest ? undefined : isOpen"
      data-testid="btn-model-toggle"
      @click="onTriggerClick"
      @keydown.down.prevent="openFromKeyboard"
      @keydown.up.prevent="openFromKeyboard"
      @keydown.escape.stop="closeAndRestoreFocus"
    >
      <ServiceIcon
        v-if="effectiveModel"
        :service="effectiveModel.service"
        :size="18"
        class="flex-shrink-0"
      />
      <Icon v-else icon="mdi:robot-outline" class="h-4 w-4 flex-shrink-0" />
      <span
        v-if="!collapseName"
        ref="nameRef"
        class="min-w-0 truncate text-xs font-medium"
        data-testid="model-chip-name"
      >
        {{ triggerModelName }}
      </span>
      <span
        v-if="currentLevelLabel"
        class="hidden flex-shrink-0 sm:inline-flex"
        data-testid="reasoning-level-current"
      >
        <ReasoningLevelIcon :level="reasoningEffort" />
      </span>
      <ChevronUpIcon class="h-4 w-4 flex-shrink-0" />
    </button>

    <DefaultModelChangeOffer
      v-if="!guest && authStore.isAuthenticated && !isOpen"
      capability="CHAT"
      :active-model-id="modelValue === null ? (defaultModelId ?? null) : modelValue"
      @applied="selectModel(null)"
    />

    <div
      v-if="isOpen"
      :id="panelId"
      class="dropdown-up left-auto right-0 flex origin-bottom-right flex-col"
      :style="panelStyle"
      data-testid="dropdown-model-panel"
      @keydown.escape.stop.prevent="closeAndRestoreFocus"
    >
      <div v-if="showFilter" class="model-filter" data-testid="section-model-filter">
        <label class="sr-only" :for="filterId">{{
          $t('chatInput.modelDropdown.filterLabel')
        }}</label>
        <span class="model-filter__icon txt-secondary" aria-hidden="true">
          <MagnifyingGlassIcon class="h-4 w-4" />
        </span>
        <input
          :id="filterId"
          ref="filterRef"
          v-model="filterQuery"
          type="text"
          autocomplete="off"
          spellcheck="false"
          enterkeyhint="go"
          class="w-full rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-[13px] pointer-coarse:text-base/5 py-1.5 pl-8 pr-8 focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          :placeholder="$t('chatInput.modelDropdown.filterPlaceholder')"
          :aria-controls="listboxId"
          data-testid="input-model-filter"
          @keydown.down.prevent="focusFirstOption"
          @keydown.enter.prevent="pickFirstMatch"
          @keydown.escape.stop.prevent="onFilterEscape"
        />
        <button
          v-if="filterQuery"
          type="button"
          class="model-filter__clear icon-ghost inline-flex h-6 w-6 items-center justify-center rounded-md"
          :aria-label="$t('chatInput.modelDropdown.clearFilter')"
          data-testid="btn-model-filter-clear"
          @click="clearFilter"
        >
          <XMarkIcon class="h-3.5 w-3.5" aria-hidden="true" />
        </button>
      </div>

      <div class="max-h-[min(18rem,42vh)] min-h-0 overflow-y-auto scroll-thin">
        <div
          :id="listboxId"
          ref="listRef"
          role="listbox"
          :aria-label="$t('chatInput.model')"
          @keydown="onListKeydown"
        >
          <button
            v-if="showDefault"
            ref="defaultRef"
            :class="['dropdown-item model-option', modelValue === null && 'dropdown-item--active']"
            type="button"
            role="option"
            :aria-selected="modelValue === null"
            data-testid="btn-model-default"
            @click="selectModel(null)"
            @keydown.down.prevent="focusNext"
            @keydown.up.prevent="onOptionUp"
          >
            <Icon icon="mdi:robot-outline" class="h-[18px] w-[18px] flex-shrink-0" />
            <span class="min-w-0 flex-1">
              <span class="model-option__name block truncate font-medium">
                {{ $t('chatInput.modelDropdown.default') }}
              </span>
              <span class="model-option__meta block truncate txt-secondary">
                {{ defaultModelName }}
              </span>
            </span>
            <CheckIcon
              v-if="modelValue === null"
              class="h-4 w-4 flex-shrink-0 text-[var(--brand)]"
            />
          </button>

          <button
            v-for="model in visibleModels"
            :key="model.id"
            ref="modelRefs"
            :class="[
              'dropdown-item model-option',
              modelValue === model.id && 'dropdown-item--active',
            ]"
            type="button"
            role="option"
            :aria-selected="modelValue === model.id"
            :data-testid="`btn-model-${model.id}`"
            @click="selectModel(model.id)"
            @keydown.down.prevent="focusNext"
            @keydown.up.prevent="onOptionUp"
          >
            <ServiceIcon :service="model.service" :size="18" class="flex-shrink-0" />
            <span class="min-w-0 flex-1">
              <span class="model-option__name block break-words text-[13px] font-medium">{{
                model.name
              }}</span>
              <span class="model-option__meta block truncate text-xs txt-secondary">{{
                withReleaseMonth(model.service, model.released, locale)
              }}</span>
            </span>
            <ModelCostBadge class="shrink-0 whitespace-nowrap" :model="model" :peers="chatModels" />
            <CheckIcon
              v-if="modelValue === model.id"
              class="h-4 w-4 flex-shrink-0 text-[var(--brand)]"
            />
          </button>

          <p
            v-if="noMatches"
            class="px-3 py-5 text-center text-[13px] txt-secondary"
            role="status"
            data-testid="text-model-filter-empty"
          >
            {{ $t('chatInput.modelDropdown.noMatch', { query: filterQuery.trim() }) }}
          </p>
        </div>
        <LockedModelOptions
          v-if="lockedModels.length > 0"
          :models="lockedModels"
          @navigate="closeMenu"
        />
      </div>

      <div
        v-if="assistantCards.length > 0"
        class="border-t border-light-border/20 p-2"
        data-testid="section-model-assistants"
      >
        <p class="px-2 pb-1 text-xs font-medium txt-secondary">
          {{ $t('chatInput.modelDropdown.assistants') }}
        </p>
        <button
          v-for="card in assistantCards"
          :key="card.id"
          type="button"
          class="dropdown-item model-option w-full"
          :data-testid="`btn-assistant-${card.id}`"
          @click="chooseAssistant(card.id)"
        >
          <span class="min-w-0 flex-1 truncate text-sm">{{ card.name }}</span>
        </button>
      </div>

      <ReasoningLevelOptions
        v-if="levels.length > 0"
        :levels="levels"
        :model-value="reasoningEffort"
        @update:model-value="selectLevel"
        @close="closeAndRestoreFocus"
      />
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useModelListKeyboard } from '@/composables/useModelListKeyboard'
import { compareProviderThenName } from '@/utils/modelOrder'
import { withReleaseMonth } from '@/utils/modelRelease'
import { CheckIcon, ChevronUpIcon, MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { Icon } from '@iconify/vue'
import { useI18n } from 'vue-i18n'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useAuthStore } from '@/stores/auth'
import DefaultModelChangeOffer from '@/components/DefaultModelChangeOffer.vue'
import LockedModelOptions from '@/components/LockedModelOptions.vue'
import ModelCostBadge from '@/components/ModelCostBadge.vue'
import ReasoningLevelOptions from '@/components/ReasoningLevelOptions.vue'
import ReasoningLevelIcon from '@/components/icons/ReasoningLevelIcon.vue'
import ServiceIcon from '@/components/icons/ServiceIcon.vue'
import { triggerHapticImpact } from '@/services/api/nativeHaptics'
import type { AIModel } from '@/types/ai-models'
import { modelPickerPanelStyle } from '@/utils/modelPickerPanel'
import { isAgentsEnabled } from '@/composables/useAgentsFeature'
import { useAgentsStore } from '@/stores/agents'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { openNewChat } from '@/composables/useNewChatOpening'

const props = withDefaults(
  defineProps<{
    modelValue: number | null
    levels?: string[]
    reasoningEffort?: string
    guest?: boolean
    collapseName?: boolean
  }>(),
  {
    levels: () => [],
    reasoningEffort: '',
    guest: false,
    collapseName: false,
  }
)

const emit = defineEmits<{
  'update:modelValue': [value: number | null]
  'update:reasoningEffort': [value: string]
  gate: []
}>()

/** Short lists scan faster than they filter; the field appears from here. */
const MODEL_FILTER_MIN = 6

/** A name cut shorter than this many pixels says less than the icon alone. */
const READABLE_NAME_PX = 48

const { t, locale } = useI18n()
const aiConfigStore = useAiConfigStore()
const authStore = useAuthStore()
const panelId = useId()
const filterId = useId()
const listboxId = useId()
const isOpen = ref(false)
const router = useRouter()
const agentsStore = useAgentsStore()
const chatsStore = useChatsStore()
const historyStore = useHistoryStore()
const assistantCards = computed(() =>
  isAgentsEnabled()
    ? agentsStore.gallery
        .filter((card) => typeof card.name === 'string' && card.name.trim() !== '')
        .slice(0, 8)
        .map((card) => ({ id: card.id as number, name: String(card.name) }))
    : []
)

watch(isOpen, (open) => {
  if (open && isAgentsEnabled() && agentsStore.gallery.length === 0) {
    void agentsStore.loadGallery()
  }
})

function chooseAssistant(id: number): Promise<void> {
  isOpen.value = false
  return openNewChat(async () => {
    if (historyStore.messages.length > 0) {
      await chatsStore.findOrCreateEmptyChat()
    }
    await router.push({ name: 'chat', query: { agentId: String(id) } })
  })
}
const filterQuery = ref('')
const filterRef = ref<HTMLInputElement | null>(null)
const listRef = ref<HTMLElement | null>(null)
const defaultRef = ref<HTMLElement | null>(null)
const modelRefs = ref<HTMLElement[]>([])
const dropdownRef = ref<HTMLElement | null>(null)
const triggerRef = ref<HTMLElement | null>(null)
const nameRef = ref<HTMLElement | null>(null)
const panelStyle = ref<{ width: string; right: string }>({
  width: 'min(23rem, calc(100vw - 1.5rem))',
  right: '0px',
})

const chatModels = computed(() => {
  const models = aiConfigStore.models.CHAT || []
  return [...models].filter((model) => model.service !== 'test').sort(compareProviderThenName)
})

const defaultModelId = computed(() => aiConfigStore.defaults.CHAT)

const defaultModel = computed(
  () => chatModels.value.find((model) => model.id === defaultModelId.value) ?? null
)

const selectedModel = computed((): AIModel | null => {
  if (props.modelValue === null) return null
  return chatModels.value.find((model) => model.id === props.modelValue) ?? null
})

/** Null while the list does not have the picked model yet: that is not the default. */
const effectiveModel = computed(() =>
  props.modelValue === null ? defaultModel.value : selectedModel.value
)

const defaultModelName = computed(
  () => defaultModel.value?.name ?? t('chatInput.modelDropdown.default')
)

const triggerModelName = computed(
  () =>
    effectiveModel.value?.name ??
    (props.modelValue === null ? t('chatInput.modelDropdown.default') : '…')
)

/** Case- and accent-insensitive, so "gemini" finds "Gemini" and "über" finds "uber". */
const normalize = (value: string): string =>
  value
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()

const filterTerms = computed(() => normalize(filterQuery.value).split(/\s+/).filter(Boolean))

const matchesFilter = (haystack: string): boolean => {
  if (filterTerms.value.length === 0) return true
  const text = normalize(haystack)
  return filterTerms.value.every((term) => text.includes(term))
}

/** The chat models a higher plan would open, before any filter. */
const lockedChat = computed(() =>
  aiConfigStore.lockedChat.filter((model) => model.service !== 'test')
)

// Every row counts, the locked ones too: they are searched with the rest.
const showFilter = computed(
  () => chatModels.value.length + lockedChat.value.length >= MODEL_FILTER_MIN
)

const visibleModels = computed(() =>
  chatModels.value.filter((model) =>
    matchesFilter(`${model.name} ${model.service} ${model.providerId ?? ''}`)
  )
)

/** The locked models under the same filter. */
const lockedModels = computed(() =>
  lockedChat.value
    .filter((model) => matchesFilter(`${model.name} ${model.service} ${model.providerId}`))
    .sort(compareProviderThenName)
)

const showDefault = computed(() =>
  matchesFilter(`${t('chatInput.modelDropdown.default')} ${defaultModelName.value}`)
)

const noMatches = computed(
  () => !showDefault.value && visibleModels.value.length === 0 && lockedModels.value.length === 0
)

const currentLevelLabel = computed(() =>
  props.reasoningEffort ? t(`chatInput.reasoningLevel.${props.reasoningEffort}`) : ''
)

const ariaLabel = computed(() =>
  currentLevelLabel.value
    ? t('chatInput.modelPicker.ariaLabel', {
        model: triggerModelName.value,
        level: currentLevelLabel.value,
      })
    : t('chatInput.modelPicker.ariaLabelNoLevel', { model: triggerModelName.value })
)

const placePanel = () => {
  const trigger = triggerRef.value
  if (!trigger) return
  const next = modelPickerPanelStyle(trigger)
  if (next) panelStyle.value = next
}

const { focusNext, focusPrevious, onTypeaheadKeydown, resetTypeahead } = useModelListKeyboard({
  defaultRef,
  modelRefs,
  labels: () => [
    ...(showDefault.value ? [t('chatInput.modelDropdown.default')] : []),
    ...visibleModels.value.map((model) => model.name),
  ],
})

const options = (): HTMLElement[] =>
  Array.from(listRef.value?.querySelectorAll<HTMLElement>('[role="option"]') ?? [])

const focusOption = (el: HTMLElement | undefined) => {
  if (!el) return
  el.focus()
  el.scrollIntoView({ block: 'nearest' })
}

const selectedOption = (): HTMLElement | undefined =>
  options().find((el) => el.getAttribute('aria-selected') === 'true')

const focusSelectedModel = async () => {
  await nextTick()
  focusOption(selectedOption() ?? options()[0])
}

const focusFirstOption = () => focusOption(options()[0])

/** Typing goes to the filter; a mouse user also lands there on open. */
const finePointer = () =>
  typeof window.matchMedia === 'function' &&
  window.matchMedia('(hover: hover) and (pointer: fine)').matches

const focusFilter = async () => {
  await nextTick()
  selectedOption()?.scrollIntoView({ block: 'nearest' })
  filterRef.value?.focus()
}

const openMenu = async (fromKeyboard = false) => {
  filterQuery.value = ''
  // Before it opens: dropdownPlacement looks at the panel the moment it is in
  // the page and would move one that still hangs in its default place.
  placePanel()
  isOpen.value = true
  await nextTick()
  if (showFilter.value && (fromKeyboard || finePointer())) {
    await focusFilter()
    return
  }
  await focusSelectedModel()
}

const closeMenu = () => {
  if (!isOpen.value) return
  isOpen.value = false
  filterQuery.value = ''
  resetTypeahead()
}

const clearFilter = () => {
  filterQuery.value = ''
  filterRef.value?.focus()
}

const onFilterEscape = () => {
  if (filterQuery.value) {
    filterQuery.value = ''
    return
  }
  closeAndRestoreFocus()
}

/** Enter in the filter takes the best match, so "son⏎" picks Sonnet. */
const pickFirstMatch = () => {
  if (filterTerms.value.length === 0) {
    void focusSelectedModel()
    return
  }
  const first = visibleModels.value[0]
  if (first) selectModel(first.id)
  else if (showDefault.value) selectModel(null)
}

const onOptionUp = () => {
  if (showFilter.value && document.activeElement === options()[0]) {
    filterRef.value?.focus()
    return
  }
  focusPrevious()
}

const onListKeydown = (event: KeyboardEvent) => {
  const printable =
    event.key.length === 1 &&
    event.key !== ' ' &&
    !event.ctrlKey &&
    !event.metaKey &&
    !event.altKey &&
    !event.isComposing
  if (showFilter.value && printable) {
    event.preventDefault()
    filterQuery.value += event.key
    filterRef.value?.focus()
    return
  }
  onTypeaheadKeydown(event)
}

const closeAndRestoreFocus = () => {
  if (!isOpen.value) return
  closeMenu()
  void nextTick(() => triggerRef.value?.focus())
}

const onTriggerClick = () => {
  triggerHapticImpact('light')
  if (props.guest) {
    emit('gate')
    return
  }
  if (isOpen.value) {
    closeAndRestoreFocus()
    return
  }
  void openMenu()
}

const openFromKeyboard = () => {
  if (props.guest) {
    emit('gate')
    return
  }
  if (!isOpen.value) {
    void openMenu(true)
    return
  }
  void focusSelectedModel()
}

const selectModel = (modelId: number | null) => {
  emit('update:modelValue', modelId)
  closeAndRestoreFocus()
}

const selectLevel = (level: string) => {
  emit('update:reasoningEffort', level)
}

const handleClickOutside = (event: MouseEvent) => {
  if (!isOpen.value) return
  const target = event.target as HTMLElement
  if (dropdownRef.value?.contains(target)) return
  closeMenu()
}

const onResize = () => isOpen.value && placePanel()

/** The closed button lacks room: its icons are cut, or its name is unreadable. */
const isCut = (): boolean => {
  const button = triggerRef.value
  const name = nameRef.value
  if (button && button.scrollWidth - button.clientWidth > 1) return true
  return name !== null && name.clientWidth < Math.min(name.scrollWidth, READABLE_NAME_PX)
}

defineExpose({ isCut })

onMounted(() => {
  document.addEventListener('click', handleClickOutside)
  window.addEventListener('resize', onResize)
})

onBeforeUnmount(() => {
  document.removeEventListener('click', handleClickOutside)
  window.removeEventListener('resize', onResize)
})
</script>

<style scoped>
.model-filter {
  position: relative;
  margin: 0 0 0.375rem;
}
.model-filter__icon {
  position: absolute;
  top: 50%;
  left: 0.625rem;
  z-index: 10;
  display: flex;
  transform: translateY(-50%);
  pointer-events: none;
}
.model-filter__clear {
  position: absolute;
  top: 50%;
  right: 0.375rem;
  transform: translateY(-50%);
}

/* Two compact lines instead of the generic menu row: name with its cost tier,
   provider underneath. About 42px a row instead of 56px. */
.model-option {
  gap: 0.625rem;
  padding: 0.3125rem 0.625rem;
  border-radius: 0.625rem;
}
.model-option + .model-option {
  margin-top: 1px;
}
.model-option__name {
  font-size: 0.8125rem;
  line-height: 1.125rem;
}
.model-option__meta {
  font-size: 0.6875rem;
  line-height: 0.875rem;
}
</style>
