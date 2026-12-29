<template>
  <Teleport :to="teleportTarget">
    <div
      v-if="open"
      class="modal-overlay fixed inset-0 bg-black/50 z-[110] flex items-center justify-center p-2 sm:p-4"
      data-testid="modal-project-calendar-feed"
      @click.self="emit('close')"
    >
      <div
        ref="panel"
        class="modal-panel surface-card rounded-2xl shadow-2xl max-w-lg w-full max-h-full overflow-y-auto scroll-thin p-4 sm:p-6 space-y-4 focus:outline-none"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
      >
        <div class="flex items-start justify-between gap-3">
          <h3 :id="titleId" class="min-w-0 text-base sm:text-lg font-semibold txt-primary">
            {{ $t('projects.calendarFeed.title') }}
          </h3>
          <button
            type="button"
            class="icon-ghost inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg"
            :aria-label="$t('common.close')"
            data-testid="btn-project-calendar-feed-close"
            @click="emit('close')"
          >
            <XMarkIcon class="h-5 w-5" aria-hidden="true" />
          </button>
        </div>

        <p v-if="feed.loading.value" class="text-sm txt-secondary" role="status">
          {{ $t('projects.calendarFeed.loading') }}
        </p>

        <div v-else-if="feed.failed.value" class="flex flex-col items-start gap-3">
          <p class="text-sm text-red-600 dark:text-red-400" role="alert">
            {{ $t('projects.calendarFeed.loadFailed') }}
          </p>
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-project-calendar-feed-retry"
            @click="feed.load()"
          >
            {{ $t('projects.items.retry') }}
          </button>
        </div>

        <template v-else-if="!feed.feed.value">
          <p class="text-sm txt-primary">{{ $t('projects.calendarFeed.what') }}</p>
          <p class="text-sm txt-secondary" data-testid="text-project-calendar-feed-warning">
            {{ $t('projects.calendarFeed.warning') }}
          </p>
          <button
            type="button"
            class="btn-primary w-full px-4 py-2.5 text-sm font-medium sm:w-auto"
            :aria-disabled="feed.busy.value"
            data-testid="btn-project-calendar-feed-create"
            @click="keepingFocus(feed.create)"
          >
            {{ $t('projects.calendarFeed.create') }}
          </button>
        </template>

        <template v-else>
          <template v-if="feed.feed.value.url">
            <div>
              <label :for="inputId" class="mb-1 block text-sm font-medium txt-primary">
                {{ $t('projects.calendarFeed.address') }}
              </label>
              <input
                :id="inputId"
                :value="feed.feed.value.url"
                readonly
                autocomplete="off"
                class="w-full min-w-0 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:ring-2 focus:ring-[var(--brand)] focus:outline-none"
                data-testid="input-project-calendar-feed"
                @focus="($event.target as HTMLInputElement).select()"
              />
            </div>
            <div class="flex flex-col gap-2 sm:flex-row">
              <button
                type="button"
                class="btn-primary flex-1 px-4 py-2.5 text-sm font-medium"
                data-testid="btn-project-calendar-feed-copy"
                @click="copy"
              >
                <span aria-live="polite">
                  {{ $t(copiedId ? 'projects.calendarFeed.copied' : 'projects.calendarFeed.copy') }}
                </span>
              </button>
              <!-- No link: what follows links on a page would get to know the address. -->
              <button
                type="button"
                class="btn-secondary flex-1 px-4 py-2.5 text-sm font-medium"
                data-testid="btn-project-calendar-feed-open"
                @click="openApp"
              >
                {{ $t('projects.calendarFeed.openApp') }}
              </button>
            </div>
            <p class="text-sm txt-secondary">{{ $t('projects.calendarFeed.how') }}</p>
          </template>
          <p v-else class="text-sm txt-primary" data-testid="text-project-calendar-feed-hidden">
            {{ $t('projects.calendarFeed.hidden') }}
          </p>

          <p class="text-sm txt-secondary">{{ $t('projects.calendarFeed.delay') }}</p>
          <p class="text-sm txt-secondary">{{ $t('projects.calendarFeed.warning') }}</p>
          <p class="text-xs txt-secondary" data-testid="text-project-calendar-feed-read">
            {{ lastRead }}
          </p>

          <div
            class="flex flex-col gap-2 border-t border-light-border/30 pt-4 dark:border-dark-border/20 sm:flex-row sm:justify-end"
          >
            <button
              type="button"
              class="btn-secondary px-4 py-2.5 text-sm font-medium"
              :aria-disabled="feed.busy.value"
              data-testid="btn-project-calendar-feed-renew"
              @click="keepingFocus(feed.renew)"
            >
              {{ $t('projects.calendarFeed.renew') }}
            </button>
            <button
              type="button"
              class="btn-danger rounded-xl px-4 py-2.5 text-sm font-medium"
              :aria-disabled="feed.busy.value"
              data-testid="btn-project-calendar-feed-off"
              @click="keepingFocus(feed.switchOff)"
            >
              {{ $t('projects.calendarFeed.off') }}
            </button>
          </div>
        </template>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, toRef, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { useCopyText } from '@/composables/useCopyText'
import { useFullscreenTeleportTarget } from '@/composables/useFullscreenTeleportTarget'
import { useModalFocus } from '@/composables/useModalFocus'
import { useNotification } from '@/composables/useNotification'
import { useProjectCalendarFeed } from '@/composables/useProjectCalendarFeed'

/**
 * "Add to my calendar": makes the address a calendar app reads the project's
 * dates from, shows it again, renews it and switches it off.
 */
const props = defineProps<{ open: boolean; projectId: string }>()
const emit = defineEmits<{ close: [] }>()

const { t, locale } = useI18n()
const { teleportTarget } = useFullscreenTeleportTarget()
const { error } = useNotification()
const { copiedId, copy: copyText } = useCopyText()
const isOpen = toRef(props, 'open')
const feed = useProjectCalendarFeed(toRef(props, 'projectId'), isOpen)

const titleId = `project-calendar-feed-${useId()}`
const inputId = `${titleId}-address`
const panel = ref<HTMLElement | null>(null)

const lastRead = computed(() => {
  const at = feed.feed.value?.lastReadAt
  if (!at) return t('projects.calendarFeed.notRead')
  const time = new Date(at).toLocaleString(locale.value, {
    dateStyle: 'medium',
    timeStyle: 'short',
  })
  return t('projects.calendarFeed.lastRead', { time })
})

useModalFocus(panel, isOpen, () => emit('close'), { paused: () => feed.asking.value })

watch(
  isOpen,
  async (shown) => {
    if (!shown) return
    await nextTick()
    panel.value?.focus()
  },
  { immediate: true }
)

/** The button that was pressed may be gone afterwards: the keyboard stays in the dialog. */
async function keepingFocus(act: () => Promise<boolean>): Promise<void> {
  if (!(await act())) return
  await nextTick()
  panel.value?.focus()
}

async function copy(): Promise<void> {
  const url = feed.feed.value?.url
  if (url && !(await copyText('address', url))) error(t('projects.calendarFeed.copyFailed'))
}

function openApp(): void {
  if (feed.appUrl.value) window.location.assign(feed.appUrl.value)
}
</script>
