<template>
  <!-- Covers the whole chat area while files are dragged over it. -->
  <Transition name="fade">
    <div
      v-if="visible"
      class="absolute inset-0 z-50 flex items-center justify-center bg-primary/10 dark:bg-primary/20 backdrop-blur-sm border-2 border-dashed border-primary rounded-lg pointer-events-none"
    >
      <div class="flex flex-col items-center gap-3 p-6 surface-card rounded-xl shadow-lg">
        <div class="w-16 h-16 rounded-full bg-primary/20 flex items-center justify-center">
          <Icon icon="mdi:cloud-upload" class="w-8 h-8 text-primary" />
        </div>
        <div class="text-center">
          <p class="text-lg font-semibold txt-primary">{{ $t('chatInput.dropFiles') }}</p>
          <p class="text-sm txt-secondary mt-1">{{ $t('chatInput.dropFilesHint') }}</p>
        </div>
      </div>
    </div>
  </Transition>
</template>

<script setup lang="ts">
import { Icon } from '@iconify/vue'

defineProps<{
  visible: boolean
}>()
</script>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
