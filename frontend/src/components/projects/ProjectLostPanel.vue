<template>
  <div
    ref="panel"
    class="mx-auto w-full max-w-2xl focus:outline-none"
    tabindex="-1"
    role="status"
    data-testid="panel-project-lost"
  >
    <EmptyState
      :title="$t('projects.lost.title', { name })"
      :hint="$t('projects.lost.hint')"
      :icon="LockClosedIcon"
      test-id="text-project-lost"
    >
      <div
        v-if="typed.length > 0"
        class="w-full space-y-2 text-left"
        data-testid="section-project-lost-typed"
      >
        <p class="text-sm font-medium txt-primary">{{ $t('projects.lost.typed') }}</p>
        <p
          class="max-h-60 overflow-y-auto whitespace-pre-wrap rounded-xl border border-light-border/30 px-3 py-2 text-sm txt-primary scroll-thin [overflow-wrap:anywhere] dark:border-dark-border/20"
          tabindex="0"
          data-testid="text-project-lost-typed"
        >
          {{ text }}
        </p>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
          data-testid="btn-project-lost-copy"
          @click="copy(KEY, text)"
        >
          {{ $t(copiedId === KEY ? 'projects.lost.copied' : 'projects.lost.copy') }}
        </button>
      </div>
      <router-link
        to="/"
        class="btn-primary px-4 py-2.5 text-sm font-medium"
        data-testid="link-project-lost-chats"
      >
        {{ $t('projects.lost.toChats') }}
      </router-link>
    </EmptyState>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { LockClosedIcon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import { useCopyText } from '@/composables/useCopyText'

/**
 * Stands in place of a project the person can no longer open: they were
 * taken out, left in another window, or sharing was switched off. What they
 * had typed and not sent stays here to be taken along.
 */
const props = defineProps<{ name: string; typed: string[] }>()

const KEY = 'typed'
const { copiedId, copy } = useCopyText()
const text = computed(() => props.typed.join('\n\n'))
const panel = ref<HTMLElement | null>(null)

// What held the focus is gone.
onMounted(() => panel.value?.focus())
</script>
