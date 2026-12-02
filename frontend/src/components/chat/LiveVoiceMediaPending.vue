<script setup lang="ts">
import { useI18n } from 'vue-i18n'

defineProps<{ type: 'image' | 'video' }>()

const { t } = useI18n()

/** Tiles per side. The wave runs across the diagonals of this grid. */
const SIDE = 6
const tiles = Array.from({ length: SIDE * SIDE }, (_, index) => ({
  key: index,
  diagonal: (index % SIDE) + Math.floor(index / SIDE),
}))
</script>

<template>
  <div
    class="live-pending surface-card border border-light-border/30 dark:border-dark-border/20"
    :class="`live-pending--${type}`"
    role="status"
    aria-live="polite"
    :data-testid="`pending-live-voice-media-${type}`"
  >
    <div class="live-pending__aurora" aria-hidden="true">
      <span class="live-pending__blob live-pending__blob--a" />
      <span class="live-pending__blob live-pending__blob--b" />
      <span class="live-pending__blob live-pending__blob--c" />
    </div>
    <div class="live-pending__tiles" aria-hidden="true">
      <span
        v-for="tile in tiles"
        :key="tile.key"
        class="live-pending__tile"
        :style="{ '--tile-delay': `${tile.diagonal * 140}ms` }"
      />
    </div>
    <div class="live-pending__label surface-card txt-primary text-sm font-medium">
      {{ t(`message.mediaJob.title.${type}`) }}
    </div>
  </div>
</template>

<style scoped>
/* The place the picture will take. Colored light drifts behind a grid of
   tiles that light up in a wave, as if the picture were being put together.
   Every hue is a brand token, so light and dark need no second definition. */
.live-pending {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  max-height: 100%;
  overflow: hidden;
  border-radius: 1rem;
  /* WebKit lets blurred children paint past a rounded overflow clip. */
  clip-path: inset(0 round 1rem);
  isolation: isolate;
}

.live-pending--image {
  aspect-ratio: 1;
}

.live-pending--video {
  aspect-ratio: 16 / 9;
}

.live-pending__aurora,
.live-pending__tiles {
  position: absolute;
  inset: 0;
}

.live-pending__blob {
  position: absolute;
  width: 70%;
  aspect-ratio: 1;
  border-radius: 50%;
  filter: blur(48px);
  opacity: 0.4;
  animation: live-pending-drift 9s ease-in-out infinite alternate;
}

.live-pending__blob--a {
  left: -20%;
  top: -20%;
  background: var(--brand);
}

.live-pending__blob--b {
  right: -25%;
  top: 10%;
  background: var(--brand-light);
  animation-duration: 11s;
  animation-delay: -4s;
}

.live-pending__blob--c {
  left: 10%;
  bottom: -35%;
  background: color-mix(in srgb, var(--brand) 55%, var(--brand-light));
  animation-duration: 13s;
  animation-delay: -7s;
}

.live-pending__tiles {
  display: grid;
  grid-template-columns: repeat(6, 1fr);
  grid-template-rows: repeat(6, 1fr);
  gap: 3px;
  padding: 3px;
}

.live-pending__tile {
  border-radius: 0.375rem;
  background: var(--brand-light);
  opacity: 0.05;
  animation: live-pending-tile 2.8s ease-in-out infinite;
  animation-delay: var(--tile-delay);
}

.live-pending__label {
  position: relative;
  max-width: calc(100% - 2rem);
  padding: 0.5rem 0.875rem;
  border-radius: 9999px;
  text-align: center;
}

@keyframes live-pending-drift {
  from {
    transform: translate3d(0, 0, 0) scale(1);
  }

  to {
    transform: translate3d(22%, 16%, 0) scale(1.25);
  }
}

@keyframes live-pending-tile {
  0%,
  55%,
  100% {
    opacity: 0.05;
    transform: scale(0.94);
  }

  22% {
    opacity: 0.4;
    transform: scale(1);
  }
}

@media (prefers-reduced-motion: reduce) {
  .live-pending__blob,
  .live-pending__tile {
    animation: none;
  }

  .live-pending__tile {
    opacity: 0.12;
  }
}
</style>
