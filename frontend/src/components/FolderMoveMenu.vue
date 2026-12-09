<template>
  <div class="relative">
    <button
      class="p-1.5 rounded-xl hover:bg-black/5 dark:hover:bg-white/5 txt-secondary hover:text-[var(--brand)] transition-colors"
      :title="$t('files.moveTo')"
      @click.stop="$emit('toggle')"
    >
      <Icon icon="heroicons:folder-arrow-down" class="w-4 h-4" />
    </button>
    <Transition name="fade">
      <div
        v-if="open"
        class="absolute right-0 top-full mt-1 z-30 w-52 surface-card !rounded-xl border border-light-border/30 dark:border-dark-border/20 shadow-xl py-1.5 overflow-hidden"
      >
        <div class="px-3 py-1.5 text-[10px] font-semibold uppercase tracking-wider txt-secondary">
          {{ $t('files.moveTo') }}
        </div>
        <button
          v-for="folder in folders"
          :key="folder.name"
          class="w-full flex items-center gap-2 px-3 py-2 text-xs txt-primary hover:bg-[var(--brand)]/10 transition-colors text-left"
          :class="{
            'text-[var(--brand)] font-medium': folder.name === currentFolder,
          }"
          @click="$emit('move', folder.name)"
        >
          <Icon
            :icon="
              folder.name === currentFolder
                ? 'heroicons:folder-open-solid'
                : 'heroicons:folder-solid'
            "
            class="w-4 h-4 shrink-0"
          />
          <span class="truncate">{{
            folderLabel(folder.name, folder.label, $t('common.folder'))
          }}</span>
          <Icon
            v-if="folder.name === currentFolder"
            icon="heroicons:check"
            class="w-3.5 h-3.5 ml-auto text-[var(--brand)]"
          />
        </button>
        <button
          v-if="canRemove"
          class="w-full flex items-center gap-2 px-3 py-2 text-xs txt-secondary hover:bg-red-500/10 hover:text-red-500 transition-colors text-left border-t border-light-border/20 dark:border-dark-border/10 mt-1.5 pt-2"
          data-testid="btn-remove-from-folder"
          @click="$emit('remove')"
        >
          <Icon icon="heroicons:folder-minus" class="w-4 h-4 shrink-0" />
          <span class="truncate">{{ $t('files.removeFromFolder') }}</span>
        </button>
        <div
          class="border-t border-light-border/20 dark:border-dark-border/10 mt-1.5 px-2 pt-2 pb-2"
        >
          <div class="relative">
            <Icon
              icon="heroicons:folder-plus"
              class="absolute left-2.5 top-1/2 -translate-y-1/2 w-4 h-4 text-[var(--brand)] pointer-events-none"
            />
            <input
              v-model="newTarget"
              type="text"
              class="w-full pl-8 pr-2 py-2 text-sm rounded-xl bg-black/[0.04] dark:bg-white/[0.04] border border-black/[0.06] dark:border-white/[0.06] txt-primary placeholder:txt-secondary focus:outline-none focus:ring-2 focus:ring-[var(--brand)]/30 transition-all"
              :placeholder="$t('files.folderPicker.newPlaceholder')"
              @keyup.enter="$emit('move', newTarget.trim())"
              @click.stop
            />
          </div>
        </div>
      </div>
    </Transition>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { Icon } from '@iconify/vue'
import { folderLabel } from '@/utils/folderLabel'

defineProps<{
  open: boolean
  folders: Array<{ name: string; label?: string | null; count: number }>
  currentFolder?: string
  /** Show the "Remove from folder" action (only meaningful when the file is in a group). */
  canRemove?: boolean
}>()

defineEmits<{
  toggle: []
  move: [folderName: string]
  remove: []
}>()

const newTarget = ref('')
</script>
