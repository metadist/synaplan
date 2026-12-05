<script setup lang="ts">
import { onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import LiveVoiceMediaPending from '@/components/chat/LiveVoiceMediaPending.vue'
import { useMediaSrc } from '@/services/api/mediaAuth'
import { dropStoppedMedia, mediaStarted, mediaStopped } from '@/services/liveVoice/playbackHold'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

const props = defineProps<{ items: LiveStageMediaItem[] }>()

const { t } = useI18n()
const strip = ref<HTMLElement | null>(null)

/*
 * In the app the page origin is capacitor://localhost, so a backend path needs
 * the server in front and a media credential, the same as in the chat.
 */
const { mediaSrc, reloadMedia } = useMediaSrc()
const retried = new Set<string>()

/** A rejected URL is most often an aged-out credential: renew it once. */
const onMediaError = async (id: string) => {
  if (retried.has(id)) return
  retried.add(id)
  await reloadMedia()
}

/** New pictures replace the old ones, so the view starts at the first again. */
watch(
  () => props.items[0]?.id,
  () => strip.value?.scrollTo?.({ left: 0 })
)

/** A video that leaves the stage while it plays sends no pause. */
watch(() => props.items.map((item) => item.id).join(), dropStoppedMedia, { flush: 'post' })
onUnmounted(dropStoppedMedia)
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
      <LiveVoiceMediaPending v-if="item.pending" :type="item.type" />
      <video
        v-else-if="item.type === 'video'"
        class="live-voice-media__content"
        :src="mediaSrc(item.url)"
        :poster="item.poster ? mediaSrc(item.poster) : undefined"
        controls
        playsinline
        preload="metadata"
        data-testid="video-live-voice-media"
        @play="mediaStarted($event.target)"
        @pause="mediaStopped($event.target)"
        @error="(mediaStopped($event.target), onMediaError(item.id))"
      />
      <img
        v-else
        class="live-voice-media__content"
        :src="mediaSrc(item.url)"
        :alt="item.alt || t('message.imageGenerated')"
        data-testid="img-live-voice-media"
        @error="onMediaError(item.id)"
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
