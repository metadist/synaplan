<template>
  <ChoiceCards
    name="delivery"
    :label="$t('config.savedTasks.delivery.label')"
    :options="options"
    :model-value="modelValue"
    @update:model-value="(value) => emit('update:modelValue', value)"
  />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SavedTaskDeliveryChoice } from '@/services/api/savedTasksApi'
import ChoiceCards from './ChoiceCards.vue'

defineProps<{
  modelValue: SavedTaskDeliveryChoice
}>()

const emit = defineEmits<{
  'update:modelValue': [value: SavedTaskDeliveryChoice]
}>()

const { t } = useI18n()

const options = computed(() => [
  {
    key: 'chat' as const,
    icon: 'heroicons:chat-bubble-left-right',
    name: t('config.savedTasks.delivery.chat'),
    summary: t('config.savedTasks.delivery.chatHint'),
  },
  {
    key: 'email' as const,
    icon: 'heroicons:envelope',
    name: t('config.savedTasks.delivery.email'),
    summary: t('config.savedTasks.delivery.emailHint'),
  },
])
</script>
