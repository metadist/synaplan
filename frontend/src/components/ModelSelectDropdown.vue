<template>
  <div class="relative">
    <button
      ref="containerRef"
      type="button"
      :disabled="disabled"
      :class="[
        'w-full px-4 py-2.5 pl-10 pr-10 rounded-xl surface-card border txt-primary text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] transition-all text-left',
        'border-light-border/30 dark:border-dark-border/20 hover:border-[var(--brand)]/50',
        isOpen && 'ring-2 ring-[var(--brand)]',
        disabled && 'opacity-50 cursor-not-allowed',
      ]"
      @click="toggle"
    >
      <span class="flex items-center gap-2 truncate">
        <span class="truncate">{{ selectedLabel }}</span>
        <ModelCostBadge
          v-if="selectedModel && selectedGroup"
          :model="selectedModel"
          :peers="selectedGroup.models"
          :capability="selectedGroup.capability"
        />
      </span>
    </button>

    <div class="absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none">
      <ServiceIcon :service="selectedModel?.service ?? ''" :size="16" />
    </div>

    <ChevronDownIcon
      :class="[
        'absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 txt-secondary pointer-events-none transition-transform',
        isOpen && 'rotate-180',
      ]"
    />

    <Teleport to="body">
      <div
        v-if="isOpen"
        ref="panelRef"
        class="fixed z-[9999] overflow-y-auto dropdown-panel"
        :style="panelStyle"
      >
        <button
          v-if="defaultOption"
          type="button"
          :class="['dropdown-item w-full', isDefaultSelected && 'dropdown-item--active']"
          @click="selectDefault"
        >
          <span class="txt-secondary italic">{{ defaultOption }}</span>
        </button>

        <template v-for="group in sortedGroups" :key="group.capability">
          <div
            v-if="groups.length > 1"
            class="px-3 py-1.5 text-[10px] font-bold uppercase tracking-widest txt-secondary bg-gray-50 dark:bg-gray-800 sticky top-0 z-10"
          >
            {{ group.label }}
          </div>
          <button
            v-for="model in group.models"
            :key="model.id"
            type="button"
            :class="['dropdown-item w-full', isSelected(model) && 'dropdown-item--active']"
            @click="selectModel(model)"
          >
            <ServiceIcon :service="model.service" :size="20" />
            <div class="flex-1 min-w-0 text-left">
              <div class="flex items-center gap-2">
                <span class="font-medium truncate">{{ model.name }}</span>
                <ModelCostBadge
                  :model="model"
                  :peers="group.models"
                  :capability="group.capability"
                />
              </div>
              <div class="text-xs txt-secondary truncate">
                {{ withReleaseMonth(model.service, model.released, locale) }}
              </div>
            </div>
          </button>
        </template>

        <div v-if="loading" class="dropdown-item w-full pointer-events-none">
          <Icon icon="heroicons:arrow-path" class="w-4 h-4 animate-spin txt-secondary" />
          <span class="txt-secondary">{{ $t('models.loading') }}</span>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, nextTick, onMounted, onUnmounted } from 'vue'
import { Icon } from '@iconify/vue'
import { ChevronDownIcon } from '@heroicons/vue/20/solid'
import ServiceIcon from '@/components/icons/ServiceIcon.vue'
import ModelCostBadge from '@/components/ModelCostBadge.vue'
import { triggerHapticImpact } from '@/services/api/nativeHaptics'
import type { AIModel, Capability } from '@/types/ai-models'
import { sortByProvider } from '@/utils/modelOrder'
import { withReleaseMonth } from '@/utils/modelRelease'
import { useI18n } from 'vue-i18n'

export interface ModelGroup {
  label: string
  models: AIModel[]
  capability: Capability | string
}

const props = withDefaults(
  defineProps<{
    modelValue: string | number | null
    groups: ModelGroup[]
    loading?: boolean
    disabled?: boolean
    valueFormat?: 'id' | 'nameService'
    defaultOption?: string
  }>(),
  {
    loading: false,
    disabled: false,
    valueFormat: 'nameService',
    defaultOption: undefined,
  }
)

const emit = defineEmits<{
  'update:modelValue': [value: string | number | null]
}>()

const containerRef = ref<HTMLElement | null>(null)
const panelRef = ref<HTMLElement | null>(null)
const isOpen = ref(false)
const panelStyle = ref<Record<string, string>>({})

const PANEL_MAX_HEIGHT = 450

const updatePanelPosition = () => {
  if (!containerRef.value) return
  const rect = containerRef.value.getBoundingClientRect()
  const spaceBelow = window.innerHeight - rect.bottom - 8
  const spaceAbove = rect.top - 8
  const maxH = Math.min(PANEL_MAX_HEIGHT, Math.max(spaceBelow, spaceAbove))
  const openAbove = spaceBelow < maxH && spaceAbove > spaceBelow

  panelStyle.value = {
    left: `${rect.left}px`,
    width: `${rect.width}px`,
    maxHeight: `${maxH}px`,
    ...(openAbove
      ? { bottom: `${window.innerHeight - rect.top + 4}px`, top: 'auto' }
      : { top: `${rect.bottom + 4}px`, bottom: 'auto' }),
  }
}

const { locale } = useI18n()

/** Each group in provider order, so one provider's models sit together. */
const sortedGroups = computed(() =>
  props.groups.map((group) => ({ ...group, models: sortByProvider(group.models) }))
)

const formatValue = (model: AIModel): string | number => {
  return props.valueFormat === 'id' ? model.id : `${model.name} (${model.service})`
}

const isSelected = (model: AIModel) => formatValue(model) === props.modelValue

/** The cost label compares a model with its own group, as the AI settings do. */
const selectedGroup = computed(() =>
  props.modelValue == null ? undefined : sortedGroups.value.find((g) => g.models.some(isSelected))
)

const selectedModel = computed(() => selectedGroup.value?.models.find(isSelected) ?? null)

const isDefaultSelected = computed(() => {
  if (!props.defaultOption) return false
  return props.modelValue === 'default' || props.modelValue == null
})

const selectedLabel = computed(() => {
  if (selectedModel.value) {
    return `${selectedModel.value.name} (${selectedModel.value.service})`
  }
  if (props.defaultOption && isDefaultSelected.value) {
    return props.defaultOption
  }
  return props.defaultOption ?? '—'
})

const toggle = () => {
  if (props.disabled) return
  triggerHapticImpact('light')
  isOpen.value = !isOpen.value
  if (isOpen.value) {
    nextTick(updatePanelPosition)
  }
}

const selectModel = (model: AIModel) => {
  emit('update:modelValue', formatValue(model))
  isOpen.value = false
}

const selectDefault = () => {
  emit('update:modelValue', props.valueFormat === 'id' ? null : 'default')
  isOpen.value = false
}

const onClickOutside = (event: MouseEvent) => {
  if (!isOpen.value) return
  const target = event.target as Node
  const inButton = containerRef.value?.contains(target)
  const inPanel = panelRef.value?.contains(target)
  if (!inButton && !inPanel) {
    isOpen.value = false
  }
}

const onKeydown = (event: KeyboardEvent) => {
  if (event.key === 'Escape' && isOpen.value) {
    isOpen.value = false
  }
}

const onScroll = () => {
  if (isOpen.value) updatePanelPosition()
}

onMounted(() => {
  document.addEventListener('click', onClickOutside)
  document.addEventListener('keydown', onKeydown)
  window.addEventListener('scroll', onScroll, true)
  window.addEventListener('resize', onScroll)
})

onUnmounted(() => {
  document.removeEventListener('click', onClickOutside)
  document.removeEventListener('keydown', onKeydown)
  window.removeEventListener('scroll', onScroll, true)
  window.removeEventListener('resize', onScroll)
})
</script>
