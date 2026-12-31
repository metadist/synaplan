<script setup lang="ts">
import { computed } from 'vue'
import LiveVoiceMedia from '@/components/chat/LiveVoiceMedia.vue'
import LiveVoiceOrb from '@/components/chat/LiveVoiceOrb.vue'
import type { LivePhase } from '@/services/liveVoice/machine'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

const props = defineProps<{
  phase: LivePhase
  status: string
  statusHint: string
  micLevel: number
  outLevel: number
  muted: boolean
  media?: LiveStageMediaItem[]
  /** On a phone the chat is shown under the circle, which moves up for it. */
  chat?: boolean
}>()

const media = computed(() => props.media ?? [])
const raised = computed(() => media.value.length > 0 || props.chat === true)
</script>

<template>
  <section
    class="live-voice-stage flex flex-col items-center bg-chat px-4 md:shrink-0 md:gap-1 md:pb-3 md:pt-6 max-md:relative"
    :class="[
      chat ? 'live-voice-stage--chat max-md:shrink-0' : 'max-md:min-h-0 max-md:flex-1',
      { 'live-voice-stage--raised': raised },
    ]"
    data-testid="section-live-voice-stage"
  >
    <div class="live-voice-stage__orb">
      <LiveVoiceOrb
        :phase="phase"
        :mic-level="micLevel"
        :out-level="outLevel"
        :muted="muted"
        :compact="raised"
      />
    </div>
    <div class="live-voice-stage__copy flex flex-col items-center gap-1">
      <p
        class="max-w-sm text-center font-medium txt-primary"
        :class="phase === 'connecting' ? 'text-lg font-semibold' : 'text-sm'"
        role="status"
        aria-live="polite"
        data-testid="live-voice-status"
      >
        {{ status }}
      </p>
      <p
        v-if="statusHint"
        class="max-w-sm text-center text-sm txt-secondary"
        data-testid="live-voice-status-hint"
      >
        {{ statusHint }}
      </p>
    </div>
    <Transition name="live-media">
      <div v-if="media.length > 0" class="live-voice-stage__media md:hidden">
        <LiveVoiceMedia :items="media" />
      </div>
    </Transition>
  </section>
</template>

<style scoped>
/* On a phone the circle is the middle of the screen, not of the space
   left above the controls. The status sits under
   it. Wider windows keep the circle at the top, above the conversation. */
@media (max-width: 767px) {
  .live-voice-stage__orb {
    position: fixed;
    left: calc(50% + (var(--edge-bar-left) - var(--edge-bar-right)) / 2);
    top: 50%;
    z-index: 20;
    transform: translate(-50%, -50%);
  }

  .live-voice-stage__copy {
    position: fixed;
    left: calc(50% + (var(--edge-bar-left) - var(--edge-bar-right)) / 2);
    top: calc(50% + 6.5rem + 0.75rem);
    z-index: 20;
    width: min(100% - 2rem - var(--edge-bar-left) - var(--edge-bar-right), 28rem);
    transform: translateX(-50%);
  }

  @media (min-width: 400px) {
    .live-voice-stage__copy {
      top: calc(50% + 8.5rem + 0.75rem);
    }
  }

  /* A picture or video was made, or the first answer came: the circle moves
     up and gets small. The media or the chat takes the space under it. The
     conversation goes on. */
  .live-voice-stage__orb,
  .live-voice-stage__copy {
    transition:
      top 450ms cubic-bezier(0.2, 0.8, 0.2, 1),
      transform 450ms cubic-bezier(0.2, 0.8, 0.2, 1);
  }

  .live-voice-stage--raised .live-voice-stage__orb {
    top: var(--live-orb-raised-top);
    transform: translate(-50%, -50%) scale(0.4);
  }

  .live-voice-stage--raised .live-voice-stage__copy {
    top: calc(var(--live-orb-raised-top) + 2.75rem);
  }

  .live-voice-stage--raised {
    --live-orb-raised-top: calc(env(safe-area-inset-top, 0px) + 6.5rem);
  }

  /* With the chat under it, the stage is only the strip the circle and its
     status sit in. */
  .live-voice-stage--chat {
    height: calc(var(--live-orb-raised-top) + 5rem);
  }

  .live-voice-stage__media {
    position: absolute;
    inset: 9.5rem 0 0.5rem;
    z-index: 10;
  }

  @media (prefers-reduced-motion: reduce) {
    .live-voice-stage__orb,
    .live-voice-stage__copy {
      transition: none;
    }
  }
}

.live-media-enter-active,
.live-media-leave-active {
  transition: opacity 300ms ease;
}

.live-media-enter-from,
.live-media-leave-to {
  opacity: 0;
}
</style>
