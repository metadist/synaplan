<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

const props = defineProps<{ items: LiveStageMediaItem[] }>()

const { t } = useI18n()
const strip = ref<HTMLElement | null>(null)

/** New pictures replace the old ones, so the view starts at the first again. */
watch(
  () => props.items[0]?.id,
  () => strip.value?.scrollTo?.({ left: 0 })
)
</script>

<template>
  <ul
    ref="strip"
    class="live-voice-media scroll-thin"
    :class="{ 'live-voice-media--single': items.length === 1 }"
    :aria-label="t('chatInput.liveVoice.mediaList')"
    data-testid="list-live-voice-media"
  >
    <li
      v-for="item in items"
      :key="item.id"
      class="live-voice-media__item"
      data-testid="item-live-voice-media"
    >
      <video
        v-if="item.type === 'video'"
        class="live-voice-media__content"
        :src="item.url"
        :poster="item.poster"
        controls
        playsinline
        preload="metadata"
        data-testid="video-live-voice-media"
      />
      <img
        v-else
        class="live-voice-media__content"
        :src="item.url"
        :alt="item.alt || t('message.imageGenerated')"
        data-testid="img-live-voice-media"
      />
    </li>
  </ul>
</template>

<style scoped>
/* One picture fills the width. With more, the next one shows at the right
   edge, so it is clear there is something to swipe to. */
.live-voice-media {
  display: flex;
  gap: 0.75rem;
  height: 100%;
  margin: 0;
  padding: 0 1rem;
  list-style: none;
  overflow-x: auto;
  overscroll-behavior-x: contain;
  scroll-snap-type: x mandatory;
  scroll-padding-inline: 1rem;
  -webkit-overflow-scrolling: touch;
}

.live-voice-media__item {
  display: flex;
  flex: 0 0 82%;
  align-items: center;
  justify-content: center;
  min-width: 0;
  scroll-snap-align: start;
}

.live-voice-media--single .live-voice-media__item {
  flex-basis: 100%;
}

.live-voice-media__content {
  max-width: 100%;
  max-height: 100%;
  border-radius: 1rem;
  object-fit: contain;
}
</style>
