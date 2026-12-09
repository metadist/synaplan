<script setup lang="ts">
import { Icon } from '@iconify/vue'

/**
 * Canonical page header — the ONE way every page starts its content area.
 *
 * Hierarchy (same on every page):
 *   [icon chip]  h1 title            [actions]
 *                subtitle
 *   [tabs / secondary chrome via default slot]
 *
 * Rules:
 * - Rendered directly on the page background, never inside a surface-card.
 * - Exactly one h1 per page, always text-2xl font-semibold. Headings under it
 *   use the type scale (`type-section`, `type-card`, `type-label`,
 *   `type-meta`; docs/FRONTEND_CONVENTIONS.md, "Typography").
 * - `icon` takes an Iconify name; heroicon components go into the #icon slot.
 * - Action buttons / filter pills belong in #actions (top-right). The title
 *   keeps its width. When the actions do not fit beside it, the row wraps
 *   them under the title instead of letting the title paint through them.
 * - Conditional actions: put the v-if on the <template #actions> itself
 *   (`<template v-if="cond" #actions>`), not on the content inside — otherwise
 *   $slots.actions stays truthy and an empty wrapper adds phantom flex-gap
 *   spacing on mobile.
 * - Tab bars (TabNav) go into the default slot so they always sit between the
 *   header and the content cards.
 * - Inside a host page (`provideEmbeddedPageHeader`) the header shrinks to an
 *   h2 with its actions; the host owns the icon, h1 and explanation.
 */
import { computed } from 'vue'
import { QuestionMarkCircleIcon } from '@heroicons/vue/24/outline'
import { useTour } from '@/composables/useTour'
import { useEmbeddedPageHeader } from './pageHeaderEmbedding'

const props = defineProps<{
  title: string
  subtitle?: string
  /** Iconify icon name, e.g. "heroicons:chat-bubble-left-right". */
  icon?: string
  /** Guided tour (src/tours) restarted by the `?` button next to the title. */
  tourId?: string
}>()

const { startTour, hasTour } = useTour()
const embedded = useEmbeddedPageHeader()
const showTourButton = computed(() => !embedded && hasTour(props.tourId))
</script>

<template>
  <header v-if="embedded" class="mb-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h2 class="text-lg font-semibold txt-primary">{{ title }}</h2>
      <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
        <slot name="actions" />
      </div>
    </div>
    <div v-if="$slots.default" class="mt-4">
      <slot />
    </div>
  </header>
  <header v-else class="mb-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-start sm:justify-between">
      <div class="flex items-start gap-3 max-w-full shrink-0">
        <span
          v-if="icon || $slots.icon"
          class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[var(--brand-alpha-light)] txt-brand"
          aria-hidden="true"
        >
          <slot name="icon">
            <Icon v-if="icon" :icon="icon" class="w-5 h-5" />
          </slot>
        </span>
        <div class="min-w-0">
          <div class="flex items-center gap-1.5">
            <h1 class="text-2xl font-semibold txt-primary">{{ title }}</h1>
            <button
              v-if="showTourButton"
              type="button"
              class="icon-ghost p-1 rounded-lg"
              :aria-label="$t('tours.common.start')"
              :title="$t('tours.common.start')"
              data-testid="btn-page-help"
              @click="startTour(tourId as string)"
            >
              <QuestionMarkCircleIcon class="w-5 h-5" />
            </button>
          </div>
          <p v-if="subtitle || $slots.subtitle" class="txt-secondary text-sm mt-1">
            <slot name="subtitle">{{ subtitle }}</slot>
          </p>
        </div>
      </div>
      <div
        v-if="$slots.actions"
        class="flex w-full min-w-0 max-w-full flex-wrap items-center gap-2 sm:w-auto sm:shrink-0"
      >
        <slot name="actions" />
      </div>
    </div>
    <div v-if="$slots.default" class="mt-4">
      <slot />
    </div>
  </header>
</template>
