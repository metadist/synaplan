<template>
  <!-- Command Palette -->
  <Transition
    enter-active-class="transition-all duration-200 ease-out"
    enter-from-class="opacity-0 scale-95"
    enter-to-class="opacity-100 scale-100"
    leave-active-class="transition-all duration-150 ease-in"
    leave-from-class="opacity-100 scale-100"
    leave-to-class="opacity-0 scale-95"
  >
    <div
      v-if="visible"
      ref="listRef"
      :style="{ maxHeight: room === null ? '70dvh' : `min(70dvh, ${room}px)` }"
      class="absolute bottom-full inset-x-0 mx-auto mb-2 max-w-[720px] surface-card border border-light-border/30 dark:border-dark-border/30 !rounded-xl z-[60] flex flex-col overflow-hidden"
      role="menu"
      data-composer-list
      data-testid="comp-command-palette"
      @click.stop
    >
      <!-- Header: keys that a touch keyboard does not have -->
      <div
        data-composer-list-hint
        class="pointer-coarse:hidden flex-shrink-0 px-4 py-3 border-b border-light-border/20 dark:border-dark-border/20 bg-black/5 dark:bg-white/5"
      >
        <p class="text-xs txt-secondary flex flex-wrap gap-x-3 gap-y-1.5">
          <span class="flex items-center gap-1.5">
            <kbd class="px-1.5 py-0.5 text-xs font-mono bg-black/10 dark:bg-white/10 rounded"
              >↑</kbd
            >
            <kbd class="px-1.5 py-0.5 text-xs font-mono bg-black/10 dark:bg-white/10 rounded"
              >↓</kbd
            >
            <span class="ml-0.5">{{ $t('commands.navigate') }}</span>
          </span>
          <span class="flex items-center gap-1.5">
            <kbd class="px-1.5 py-0.5 text-xs font-mono bg-black/10 dark:bg-white/10 rounded"
              >Enter</kbd
            >
            <span class="ml-0.5">{{ $t('commands.select') }}</span>
          </span>
          <span class="flex items-center gap-1.5">
            <kbd class="px-1.5 py-0.5 text-xs font-mono bg-black/10 dark:bg-white/10 rounded"
              >Esc</kbd
            >
            <span class="ml-0.5">{{ $t('commands.close') }}</span>
          </span>
        </p>
      </div>

      <!-- Content -->
      <div
        v-if="filteredCommands.length === 0"
        data-composer-list-empty
        class="flex-1 flex items-center justify-center px-4 py-6 text-sm txt-secondary"
      >
        {{ $t('commands.noResults') }}
      </div>
      <div v-else class="flex-1 overflow-y-auto scroll-thin py-1">
        <button
          v-for="(cmd, index) in filteredCommands"
          :key="cmd.name"
          :ref="(el) => setItemRef(el, index)"
          :class="[
            'dropdown-item w-full text-left',
            selectedIndex === index && 'dropdown-item--active',
          ]"
          role="menuitem"
          type="button"
          @click="selectCommand(cmd)"
          @mousemove="selectedIndex = index"
        >
          <div class="flex items-start gap-3 min-w-0">
            <Icon :icon="cmd.icon" class="w-5 h-5 flex-shrink-0 text-[var(--brand)]" />
            <div class="flex-1 min-w-0">
              <div class="font-mono text-sm font-semibold txt-primary">{{ cmd.usage }}</div>
              <div class="text-xs txt-secondary truncate">{{ cmd.description }}</div>
            </div>
          </div>
        </button>
      </div>
    </div>
  </Transition>

  <!-- The cursor stays in the message field, so a screen reader hears the marked row from here. -->
  <p class="sr-only" role="status" data-testid="text-command-spoken">{{ spoken }}</p>
</template>

<script setup lang="ts">
import { ref, computed, watch, nextTick, type ComponentPublicInstance } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { useCommandsStore, type Command } from '@/stores/commands'
import { useRoomAbove } from '@/composables/useRoomAbove'

const { t } = useI18n()
const commandsStore = useCommandsStore()

interface Props {
  visible: boolean
  query: string
}

const props = defineProps<Props>()

const emit = defineEmits<{
  select: [command: Command]
  close: []
}>()

const listRef = ref<HTMLElement | null>(null)
const room = useRoomAbove(
  listRef,
  () => props.visible,
  () => emit('close')
)

const selectedIndex = ref(0)
const itemRefs = ref<Array<HTMLElement | null>>([])

const setItemRef = (el: Element | ComponentPublicInstance | null, index: number) => {
  if (el && el instanceof HTMLElement) {
    itemRefs.value[index] = el
  }
}

const filteredCommands = computed(() => {
  const allCommands = commandsStore.commands

  const query = props.query.toLowerCase().replace(/^\//, '').trim()

  if (!query) {
    return allCommands
  }

  return allCommands.filter(
    (cmd) =>
      cmd.name.toLowerCase().includes(query) ||
      cmd.description.toLowerCase().includes(query) ||
      cmd.usage.toLowerCase().includes(query)
  )
})

const spoken = computed(() => {
  if (!props.visible) return ''
  const command = filteredCommands.value[selectedIndex.value]
  return command ? `${command.usage}, ${command.description}` : t('commands.noResults')
})

watch(
  () => props.visible,
  (visible) => {
    if (visible) {
      selectedIndex.value = 0
      itemRefs.value = []
    }
  }
)

watch(filteredCommands, () => {
  selectedIndex.value = 0
})

const selectCommand = (cmd: Command) => {
  emit('select', cmd)
}

const handleKeyDown = (e: KeyboardEvent) => {
  if (!props.visible) return
  if (e.key === 'Escape') {
    e.preventDefault()
    e.stopPropagation()
    emit('close')
    return
  }
  if (filteredCommands.value.length === 0) return

  if (e.key === 'ArrowDown') {
    e.preventDefault()
    e.stopPropagation()
    selectedIndex.value = Math.min(selectedIndex.value + 1, filteredCommands.value.length - 1)
    scrollToSelected()
  } else if (e.key === 'ArrowUp') {
    e.preventDefault()
    e.stopPropagation()
    selectedIndex.value = Math.max(selectedIndex.value - 1, 0)
    scrollToSelected()
  } else if (e.key === 'Enter' && filteredCommands.value.length > 0) {
    e.preventDefault()
    e.stopPropagation()
    if (filteredCommands.value[selectedIndex.value]) {
      selectCommand(filteredCommands.value[selectedIndex.value])
    }
  } else if (e.key === 'Tab') {
    e.preventDefault()
    e.stopPropagation()
    if (filteredCommands.value[selectedIndex.value]) {
      selectCommand(filteredCommands.value[selectedIndex.value])
    }
  }
}

const scrollToSelected = () => {
  nextTick(() => {
    const item = itemRefs.value[selectedIndex.value]
    if (item) {
      item.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
    }
  })
}

defineExpose({ handleKeyDown })
</script>
