<template>
  <div ref="root" class="relative" data-testid="iam-permission-select">
    <button
      ref="trigger"
      type="button"
      class="dropdown-trigger w-full justify-between border border-light-border/30 dark:border-dark-border/8 bg-[var(--bg-card)] txt-primary text-sm rounded-xl px-3 py-2 min-h-[42px] disabled:opacity-50 disabled:cursor-not-allowed"
      :aria-expanded="open"
      :aria-label="$t('iam.dialog.permission')"
      :disabled="disabled"
      data-testid="btn-iam-permission"
      @click="open = !open"
    >
      <span>{{ $t(permissionLabelKey(kind, modelValue)) }}</span>
      <Icon icon="heroicons:chevron-down" class="w-4 h-4 txt-secondary shrink-0" />
    </button>
    <ul
      v-if="open"
      class="dropdown-panel absolute z-50 mt-1 w-max min-w-full max-w-80 right-0"
      data-testid="list-iam-permission"
    >
      <li v-for="level in levels" :key="level">
        <button
          type="button"
          class="dropdown-item w-full flex-col !items-start gap-0.5"
          :class="level === modelValue ? 'dropdown-item--active' : ''"
          :data-testid="`btn-iam-permission-${level}`"
          @click="pick(level)"
        >
          <span class="font-medium">{{ $t(permissionLabelKey(kind, level)) }}</span>
          <span class="text-xs txt-secondary font-normal">{{ consequence(level) }}</span>
        </button>
      </li>
    </ul>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { useI18n } from 'vue-i18n'
import { permissionLabelKey, type ShareKind, shareConsequenceKey } from '@/utils/shareCopy'

const props = withDefaults(
  defineProps<{
    modelValue: string
    allowed: string[]
    kind: ShareKind
    /** A change could not be saved right now (e.g. an inert everyone share). */
    disabled?: boolean
  }>(),
  { disabled: false }
)

const emit = defineEmits<{
  'update:modelValue': [value: string]
}>()

const { t } = useI18n()
const open = ref(false)
const root = ref<HTMLElement | null>(null)
const trigger = ref<HTMLButtonElement | null>(null)

const levels = computed(() =>
  ['read', 'use', 'edit', 'manage'].filter((level) => props.allowed.includes(level))
)

const consequence = (level: string) => t(shareConsequenceKey(props.kind, level))

const pick = (level: string) => {
  emit('update:modelValue', level)
  open.value = false
}

const onDocumentClick = (event: MouseEvent) => {
  if (root.value && !root.value.contains(event.target as Node)) {
    open.value = false
  }
}

// Capture phase: the open menu takes Escape before the dialog around it does.
const onDocumentKeydown = (event: KeyboardEvent) => {
  if (event.key !== 'Escape' || !open.value) return
  event.preventDefault()
  open.value = false
  trigger.value?.focus()
}

onMounted(() => {
  document.addEventListener('mousedown', onDocumentClick)
  document.addEventListener('keydown', onDocumentKeydown, true)
})
onUnmounted(() => {
  document.removeEventListener('mousedown', onDocumentClick)
  document.removeEventListener('keydown', onDocumentKeydown, true)
})
</script>
