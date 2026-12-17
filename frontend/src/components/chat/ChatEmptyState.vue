<template>
  <!-- The empty chat: a heading, a hint and the suggested first steps. -->
  <div class="flex flex-col items-center justify-center px-6 py-8 gap-6" data-testid="state-empty">
    <div class="text-center">
      <div
        v-if="incognitoStore.active"
        class="w-12 h-12 mx-auto mb-3 rounded-full surface-chip flex items-center justify-center"
      >
        <Icon icon="mdi:incognito" class="w-6 h-6 txt-brand" aria-hidden="true" />
      </div>
      <h2 class="text-2xl font-semibold txt-primary mb-2 text-balance max-w-md mx-auto">
        {{ title }}
      </h2>
      <p class="txt-secondary">
        {{ hint }}
      </p>
    </div>

    <slot name="mix" />

    <AssistantStarterPrompts
      v-if="starterPrompts.length > 0"
      :prompts="starterPrompts"
      @pick="emit('pick', $event)"
    />
    <GettingStartedChecklist v-if="showChecklist" />
    <SelfAwareEmptyHint v-if="showSelfAwareHint" @ask="emit('pick', $event)" />
    <MarketingNews v-if="showMarketingNews" />
  </div>
</template>

<script setup lang="ts">
import { Icon } from '@iconify/vue'
import MarketingNews from '@/components/MarketingNews.vue'
import AssistantStarterPrompts from '@/components/assistants/AssistantStarterPrompts.vue'
import GettingStartedChecklist from '@/components/chat/GettingStartedChecklist.vue'
import SelfAwareEmptyHint from '@/components/chat/SelfAwareEmptyHint.vue'
import { useIncognitoStore } from '@/stores/incognito'

defineProps<{
  title: string
  hint: string
  /** Starters of the pinned assistant; empty when none is pinned. */
  starterPrompts: string[]
  showChecklist: boolean
  showSelfAwareHint: boolean
  showMarketingNews: boolean
}>()

const emit = defineEmits<{
  pick: [prompt: string]
}>()

const incognitoStore = useIncognitoStore()
</script>
