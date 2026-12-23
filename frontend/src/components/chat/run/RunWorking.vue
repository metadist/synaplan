<template>
  <div
    class="rw-strip"
    :data-scene="scene"
    :data-stopping="card.stopping ? '' : undefined"
    data-testid="run-working"
  >
    <div class="rw-bird" aria-hidden="true">
      <img v-if="customIconSrc" :src="customIconSrc" alt="" draggable="false" class="rw-logo" />
      <div v-else class="rw-mark" :style="{ '--rw-mask': birdMask }" />
    </div>
    <RunWorkingScene :scene="scene" />
    <span class="rw-clock txt-secondary" aria-hidden="true" data-testid="text-run-clock">
      {{ clock }}
    </span>
    <div
      v-if="progress"
      class="rw-track"
      role="progressbar"
      :aria-label="t('chat.run.plan')"
      aria-valuemin="0"
      :aria-valuemax="progress.total"
      :aria-valuenow="progress.done"
      :aria-valuetext="t('chat.run.planDone', { done: progress.done, total: progress.total })"
      data-testid="run-working-progress"
    >
      <div class="rw-fill" :style="{ width: `${Math.round(progress.share * 100)}%` }" />
    </div>
    <div v-else class="rw-track" aria-hidden="true">
      <div class="rw-fill rw-glide" />
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import '@/assets/run-working.css'
import { useBrandLogo } from '@/composables/useBrandLogo'
import { useTheme } from '@/composables/useTheme'
import type { RunCardState } from '@/services/chat/run/runCard'
import { planProgress, workedClock, workingScene } from '@/services/chat/run/runWorking'
import RunWorkingScene from './RunWorkingScene.vue'

/**
 * The bird at work, below the steps of a run that works: the brand bird acts
 * out what the run does now, the task plays out beside it, and the track
 * fills with the plan (it glides while the run keeps none). A clock counts
 * the time worked. When the run ends the bird takes off (RunSteps wraps the
 * strip in its leave transition). A hoster's own icon or logo stands in for
 * the bird.
 */
const props = defineProps<{
  card: RunCardState
}>()

const { t } = useI18n()
const { isDark } = useTheme()
const { customIconSrc } = useBrandLogo(isDark)

// Only the shape counts: the mask paints the bird in the brand color of the theme.
const birdMask = `url(${import.meta.env.BASE_URL}single_bird-dark.svg)`

const scene = computed(() => workingScene(props.card))
const progress = computed(() => planProgress(props.card.plan))

const now = ref(Date.now())
const ticker = setInterval(() => {
  now.value = Date.now()
}, 1000)
const clock = computed(() => workedClock(now.value - props.card.startedAt))

onUnmounted(() => clearInterval(ticker))
</script>
