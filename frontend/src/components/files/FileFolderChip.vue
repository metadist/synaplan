<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { folderLabel } from '@/utils/folderLabel'

/** The folder a file sits in, as a link that opens the folder. */
const props = defineProps<{
  groupKey: string
  label?: string | null
}>()

const emit = defineEmits<{
  open: [groupKey: string]
}>()

const { t } = useI18n()
const name = computed(() => folderLabel(props.groupKey, props.label, t('common.folder')))
</script>

<template>
  <button
    type="button"
    class="inline-flex items-center gap-0.5 min-w-0 text-[10px] text-[var(--brand)]/70 transition-colors hover:text-[var(--brand)]"
    :title="name"
    data-testid="btn-file-folder"
    @click="emit('open', groupKey)"
  >
    <Icon icon="heroicons:folder-solid" class="w-3 h-3 shrink-0" />
    <span class="truncate">{{ name }}</span>
  </button>
</template>
