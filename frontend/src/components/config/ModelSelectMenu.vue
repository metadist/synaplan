<template>
  <div ref="root" class="relative space-y-2" :class="open ? 'z-10' : 'z-0'">
    <p :id="labelId" class="flex items-center gap-2 text-sm font-semibold txt-primary">
      <CpuChipIcon class="h-4 w-4 text-[var(--brand)]" aria-hidden="true" />
      <span class="min-w-0 flex-1">{{ label }}</span>
    </p>
    <div class="relative">
      <button
        ref="trigger"
        type="button"
        :class="triggerClass"
        :disabled="disabled"
        aria-haspopup="listbox"
        :aria-expanded="open"
        :aria-controls="menuId"
        :aria-labelledby="`${labelId} ${valueId}`"
        :data-testid="testId"
        @click="toggle"
      >
        <span class="flex items-center gap-2 truncate">
          <span :id="valueId" class="truncate" :class="{ 'txt-model-placeholder': !selected }">
            {{ triggerText }}
          </span>
          <ModelCostBadge
            v-if="selected"
            :model="selected"
            :peers="models"
            :capability="capability"
          />
        </span>
      </button>
      <div class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2">
        <ServiceIcon :service="selected?.service ?? ''" :size="16" />
      </div>
      <ChevronDownIcon
        :class="[
          'pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 txt-secondary transition-transform',
          open && 'rotate-180',
        ]"
        aria-hidden="true"
      />
      <div
        v-if="open"
        :id="menuId"
        class="absolute z-50 mt-2 flex max-h-[60vh] w-full flex-col dropdown-panel"
        role="listbox"
        :aria-labelledby="labelId"
        :data-testid="`menu-${testId}`"
      >
        <LiveVoiceMenuFilter
          v-if="showFilter"
          ref="filterField"
          v-model="filter"
          :test-id="`${testId}-filter`"
          :label="t('config.aiModels.dropdownFilterLabel')"
          :placeholder="t('config.aiModels.dropdownFilterPlaceholder')"
          @submit="chooseFirst"
          @escape="onFilterEscape"
        />
        <div class="flex min-h-0 flex-col gap-1 overflow-y-auto pt-2">
          <button
            type="button"
            role="option"
            :aria-selected="modelValue === null"
            :class="['dropdown-item w-full', modelValue === null && 'dropdown-item--active']"
            :data-testid="`btn-${testId}-auto`"
            @click="choose(null)"
          >
            <span class="txt-model-placeholder">{{ autoLabel }}</span>
          </button>
          <button
            v-for="model in visibleModels"
            :key="model.id"
            type="button"
            role="option"
            :aria-selected="model.id === modelValue"
            :class="['dropdown-item w-full', model.id === modelValue && 'dropdown-item--active']"
            :data-testid="`btn-${testId}-option`"
            @click="choose(model.id)"
          >
            <ServiceIcon :service="model.service" :size="20" />
            <span class="min-w-0 flex-1 text-left">
              <span class="flex items-center gap-2">
                <span class="truncate font-medium">{{ model.name }}</span>
                <ModelCostBadge :model="model" :peers="models" :capability="capability" />
              </span>
              <span class="block truncate text-xs txt-secondary">{{ model.service }}</span>
            </span>
          </button>
          <p
            v-if="filter.trim() && visibleModels.length === 0"
            class="px-3 py-2 text-sm txt-secondary"
            :data-testid="`text-${testId}-filter-empty`"
          >
            {{ t('config.aiModels.dropdownNoMatch', { query: filter.trim() }) }}
          </p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronDownIcon, CpuChipIcon } from '@heroicons/vue/24/outline'
import ModelCostBadge from '@/components/ModelCostBadge.vue'
import LiveVoiceMenuFilter from '@/components/config/LiveVoiceMenuFilter.vue'
import ServiceIcon from '@/components/icons/ServiceIcon.vue'
import type { AIModel } from '@/types/ai-models'

const props = withDefaults(
  defineProps<{
    /** Base for the element ids, unique on the page. */
    menuKey: string
    label: string
    models: readonly AIModel[]
    modelValue: number | null
    /** First row and trigger text while no model is picked. */
    autoLabel: string
    testId: string
    /** Trigger text while the saved model is no longer in the list. */
    unavailableLabel?: string
    capability?: string
    disabled?: boolean
  }>(),
  { unavailableLabel: undefined, capability: 'CHAT', disabled: false }
)

const emit = defineEmits<{
  'update:modelValue': [id: number | null]
}>()

/** Same cutoff as the other model menus: a short list is faster to scan than to filter. */
const FILTER_MIN = 6

const { t } = useI18n()
const root = ref<HTMLElement | null>(null)
const trigger = ref<HTMLButtonElement | null>(null)
const filterField = ref<{ focus: () => void } | null>(null)
const open = ref(false)
const filter = ref('')

const labelId = computed(() => `${props.menuKey}-label`)
const menuId = computed(() => `${props.menuKey}-menu`)
const valueId = computed(() => `${props.menuKey}-value`)
const selected = computed(() => props.models.find((model) => model.id === props.modelValue) ?? null)
/** A saved model that left the list is not "Auto": say so instead of hiding the override. */
const triggerText = computed(() => {
  if (selected.value) return selected.value.name
  if (props.modelValue !== null && props.unavailableLabel) return props.unavailableLabel
  return props.autoLabel
})
const showFilter = computed(() => props.models.length >= FILTER_MIN)

const triggerClass = computed(() => [
  'w-full px-4 py-3 pl-10 pr-10 rounded-xl surface-card border txt-primary text-sm text-left focus:outline-none focus:ring-2 focus:ring-[var(--brand)] transition-all',
  'border-light-border/30 dark:border-dark-border/20 hover:border-[var(--brand)]/50',
  open.value ? 'ring-2 ring-[var(--brand)]' : '',
  'disabled:opacity-60 disabled:cursor-not-allowed disabled:hover:border-light-border/30 dark:disabled:hover:border-dark-border/20',
])

function normalize(value: string): string {
  return value
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
}

const visibleModels = computed(() => {
  const terms = normalize(filter.value).split(/\s+/).filter(Boolean)
  if (terms.length === 0) return props.models
  return props.models.filter((model) => {
    const text = normalize(`${model.name} ${model.service} ${model.providerId ?? ''}`)
    return terms.every((term) => text.includes(term))
  })
})

watch(open, (value) => {
  if (!value) filter.value = ''
})
/** A save disables the trigger and the browser drops its focus; give it back afterwards. */
let refocusAfterSave = false
watch(
  () => props.disabled,
  (value) => {
    if (value) {
      open.value = false
      refocusAfterSave = document.activeElement === trigger.value
      return
    }
    if (refocusAfterSave) void nextTick(() => trigger.value?.focus())
    refocusAfterSave = false
  }
)

function toggle(): void {
  if (props.disabled) return
  open.value = !open.value
  if (open.value && showFilter.value) void nextTick(() => filterField.value?.focus())
}

function close(refocus: boolean): void {
  open.value = false
  if (refocus) trigger.value?.focus()
}

function choose(id: number | null): void {
  close(true)
  if (id !== props.modelValue) emit('update:modelValue', id)
}

function chooseFirst(): void {
  const first = visibleModels.value[0]
  if (first) choose(first.id)
}

function onFilterEscape(): void {
  if (filter.value) {
    filter.value = ''
    filterField.value?.focus()
    return
  }
  close(true)
}

function onDocumentClick(event: MouseEvent): void {
  if (!open.value) return
  const target = event.target
  if (target instanceof Node && root.value?.contains(target)) return
  close(false)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && open.value && !event.isComposing) close(true)
}

onMounted(() => {
  document.addEventListener('click', onDocumentClick)
  document.addEventListener('keydown', onKeydown)
})
onBeforeUnmount(() => {
  document.removeEventListener('click', onDocumentClick)
  document.removeEventListener('keydown', onKeydown)
})
</script>
