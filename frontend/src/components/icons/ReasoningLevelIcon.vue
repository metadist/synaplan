<template>
  <span
    v-if="fill !== null"
    class="relative inline-block flex-shrink-0"
    :style="{ width: `${size}px`, height: `${size}px` }"
    :data-level="level"
    :data-fill="fill.toFixed(2)"
    aria-hidden="true"
  >
    <Brain
      class="absolute inset-0"
      :size="size"
      :style="{ clipPath: `inset(0 0 ${100 - edge}% 0)` }"
    />
    <span
      v-if="fill > 0"
      class="absolute inset-0 text-[var(--brand)]"
      :style="{ clipPath: `inset(${edge}% 0 0 0)` }"
      data-testid="reasoning-level-fill"
    >
      <svg class="absolute inset-0 h-full w-full fill-current" viewBox="0 0 24 24">
        <circle v-for="lobe in LOBES" :key="lobe.join()" :cx="lobe[0]" :cy="lobe[1]" :r="lobe[2]" />
        <rect x="8" y="5" width="8" height="13" />
      </svg>
      <Brain class="absolute inset-0" :size="size" />
      <svg
        class="absolute inset-0 h-full w-full fill-none stroke-[var(--on-brand)]"
        viewBox="0 0 24 24"
        stroke-width="1.5"
        stroke-linecap="round"
      >
        <path d="M12 6.5v11" />
      </svg>
    </span>
  </span>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { Brain } from 'lucide-vue-next'
import { reasoningLevelFill } from '@/utils/reasoningLevel'

const props = withDefaults(defineProps<{ level: string; size?: number }>(), { size: 18 })

/**
 * The inside of the outline brain as circles [cx, cy, r] on its 24 grid. The
 * lobes run along the outline's arcs, so below the level the brain is solid;
 * the line between its halves stays drawn on it in the ink for a brand fill.
 */
const LOBES: ReadonlyArray<readonly [number, number, number]> = [
  [9, 5, 3],
  [15, 5, 3],
  [7, 9, 4],
  [17, 9, 4],
  [6, 14, 4],
  [18, 14, 4],
  [8, 18, 4],
  [16, 18, 4],
]

/** The inside of the outline runs from y 3 to y 21 of the 24 grid. */
const INNER_TOP = 3
const INNER_BOTTOM = 21

const fill = computed(() => reasoningLevelFill(props.level))

/**
 * Where the level stands, in percent of the icon from the top: below it the
 * brain is solid in the brand colour, above it an outline in the text colour.
 * The level is measured inside the outline, so a low one already shows; at
 * the maximum the whole brain is solid. Hover turns the text colour into the
 * brand, and the level still shows, because the part above it stays hollow.
 */
const edge = computed(() => {
  const share = fill.value ?? 0
  if (share <= 0) return 100
  if (share >= 1) return 0
  const y = INNER_BOTTOM - (INNER_BOTTOM - INNER_TOP) * share
  return Number(((y / 24) * 100).toFixed(2))
})
</script>
