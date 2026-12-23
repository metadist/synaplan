<template>
  <svg class="rw-scene" viewBox="0 0 96 48" aria-hidden="true" focusable="false">
    <g v-if="scene === 'think'">
      <g>
        <circle class="rw-ink rw-puff" cx="5" cy="41" r="1.5" />
        <circle class="rw-ink rw-puff" cx="11" cy="34" r="2.5" />
      </g>
      <g class="rw-cloud">
        <path
          class="rw-ink rw-paper"
          d="M25 34h45a8.5 8.5 0 0 0 1-17a12.5 12.5 0 0 0-23.5-6a10 10 0 0 0-16.5 6.5a8.5 8.5 0 0 0-6 16.5z"
        />
        <g>
          <circle class="rw-accent rw-dot" cx="38" cy="24" r="2.6" />
          <circle class="rw-accent rw-dot" cx="48" cy="24" r="2.6" />
          <circle class="rw-accent rw-dot" cx="58" cy="24" r="2.6" />
        </g>
      </g>
    </g>

    <g v-else-if="scene === 'search'">
      <path class="rw-faint" d="M8 13h50M8 25h68M8 37h40" />
      <g class="rw-lens">
        <circle class="rw-accent-ink rw-ping" r="8" />
        <circle class="rw-accent" r="8" opacity="0.14" />
        <circle class="rw-ink" r="8" stroke-width="2.5" />
        <path class="rw-ink" d="M6 6l6 6" stroke-width="3" />
      </g>
    </g>

    <g v-else-if="scene === 'read'">
      <path class="rw-ink rw-paper" d="M48 12Q34 6 18 9v31q16-3 30 3z" />
      <path class="rw-ink rw-paper" d="M48 12q14-6 30-3v31q-16-3-30 3z" />
      <path
        class="rw-faint"
        d="M24 16l18 2M24 23l18 2M24 30l18 2M54 18l18-2M54 25l18-2M54 32l12-1"
      />
      <path class="rw-ink rw-paper rw-page-turn" d="M48 12q14-6 30-3v31q-16-3-30 3z" />
    </g>

    <g v-else-if="scene === 'make'">
      <path class="rw-ink rw-paper" d="M30 4h26l10 10v30H30z" />
      <path class="rw-ink" d="M56 4v10h10" />
      <g>
        <path class="rw-accent-ink rw-write" pathLength="1" d="M36 20h24" stroke-width="2.5" />
        <path class="rw-accent-ink rw-write" pathLength="1" d="M36 26h24" stroke-width="2.5" />
        <path class="rw-accent-ink rw-write" pathLength="1" d="M36 32h21" stroke-width="2.5" />
        <path class="rw-accent-ink rw-write" pathLength="1" d="M36 38h13" stroke-width="2.5" />
      </g>
      <g class="rw-pencil">
        <path class="rw-ink rw-paper" d="M0 0l2-6.5L13-17.5l4.5 4.5L6.5-2z" />
        <path class="rw-ink" d="M2-6.5L6.5-2" />
      </g>
      <g class="rw-check">
        <circle class="rw-accent" cx="72" cy="38" r="7" />
        <path class="rw-check-mark" d="M68.5 38.2l2.4 2.4 4.6-4.8" />
      </g>
    </g>

    <g v-else-if="scene === 'media'">
      <rect class="rw-ink rw-paper" x="22" y="6" width="52" height="36" rx="5" />
      <circle class="rw-accent rw-sun" cx="36" cy="17" r="4" />
      <path class="rw-accent rw-develop" d="M24 40l16-15 10 9 8-7 14 13z" />
      <path class="rw-ink" d="M24 40l16-15 10 9 8-7 14 13" />
      <g>
        <path class="rw-accent rw-spark" d="M84 1q0 6 6 6-6 0-6 6 0-6-6-6 6 0 6-6z" />
        <path class="rw-accent rw-spark" d="M13 30q0 5 5 5-5 0-5 5 0-5-5-5 5 0 5-5z" />
        <path class="rw-accent rw-spark" d="M85 30q0 5 5 5-5 0-5 5 0-5-5-5 5 0 5-5z" />
      </g>
    </g>

    <g v-else-if="scene === 'send'">
      <path class="rw-ink rw-trail" d="M4 42C30 42 54 28 90 6" opacity="0.5" />
      <g class="rw-plane">
        <path class="rw-ink rw-paper" d="M-8-6L9 0-8 6-5 0z" />
        <path class="rw-accent-ink" d="M-5 0H9" />
      </g>
    </g>

    <g v-else-if="scene === 'code'">
      <rect class="rw-ink rw-paper" x="14" y="4" width="68" height="40" rx="5" />
      <path class="rw-ink" d="M14 12h68" />
      <path class="rw-accent-ink" d="M20 18l3 3-3 3" />
      <g>
        <path class="rw-faint rw-type" pathLength="1" d="M27 21h34" />
        <path class="rw-faint rw-type" pathLength="1" d="M20 29h33" />
        <path class="rw-faint rw-type" pathLength="1" d="M20 37h25" />
      </g>
      <g class="rw-cursor">
        <rect class="rw-accent rw-caret" width="3.5" height="6" rx="0.5" />
      </g>
    </g>

    <g v-else>
      <g class="rw-gear">
        <circle
          class="rw-ink"
          cx="36"
          cy="27"
          r="14"
          stroke-width="5"
          stroke-linecap="butt"
          stroke-dasharray="3.3 2.98"
        />
        <circle class="rw-ink rw-paper" cx="36" cy="27" r="10.5" />
        <circle class="rw-accent" cx="36" cy="27" r="3.5" />
      </g>
      <g class="rw-gear rw-gear-small">
        <circle
          class="rw-ink"
          cx="63"
          cy="13"
          r="8.5"
          stroke-width="4"
          stroke-linecap="butt"
          stroke-dasharray="3 2.93"
        />
        <circle class="rw-ink rw-paper" cx="63" cy="13" r="6" />
        <circle class="rw-accent" cx="63" cy="13" r="2.2" />
      </g>
    </g>
  </svg>
</template>

<script setup lang="ts">
import type { WorkingScene } from '@/services/chat/run/runWorking'

/** What the bird works on, drawn to its right: a thought, a search, a page, a file, a picture, a letter, code or gears. */
defineProps<{
  scene: WorkingScene
}>()
</script>
