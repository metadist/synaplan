<template>
  <div
    ref="root"
    class="relative mb-3"
    role="search"
    :aria-label="$t('projects.search.label')"
    data-testid="section-project-search"
    @focusout="onFocusOut"
    @keydown.esc="onEscape"
  >
    <div class="relative">
      <MagnifyingGlassIcon
        class="pointer-events-none absolute left-3 top-1/2 z-10 h-4 w-4 -translate-y-1/2 txt-secondary"
        aria-hidden="true"
      />
      <!-- On touch the type is 16 px: below that, Safari on a phone zooms into the page. -->
      <input
        ref="field"
        v-model="search.query.value"
        type="search"
        autocomplete="off"
        autocorrect="off"
        enterkeyhint="search"
        maxlength="200"
        class="w-full pl-9 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm [@media(pointer:coarse)]:text-base focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        :placeholder="$t('projects.search.label')"
        :aria-label="$t('projects.search.label')"
        :aria-controls="panelId"
        data-testid="input-project-search"
        @focus="open = true"
        @click="open = true"
        @input="open = true"
        @keydown.enter.prevent="onEnter"
        @keydown.down.prevent="step(1)"
      />
    </div>
    <!-- Always there: a screen reader only announces a region it already knows. -->
    <p class="sr-only" role="status" data-testid="text-project-search-status">{{ status }}</p>
    <div
      v-show="shown"
      :id="panelId"
      class="dropdown-panel scroll-thin !bg-[var(--bg-sidebar-panel-solid,var(--bg-card))] absolute inset-x-0 top-full z-40 mt-1 max-h-[min(32rem,60dvh)] overflow-y-auto p-2"
      data-testid="panel-project-search"
      @keydown.down.prevent="step(1)"
      @keydown.up.prevent="step(-1)"
      @mousedown="onPanelPress"
    >
      <p
        v-if="search.state.value === 'failed' || search.state.value === 'limited'"
        class="px-2 py-2 text-sm text-red-600 dark:text-red-400"
        role="alert"
        data-testid="text-project-search-failed"
      >
        {{ $t(`projects.search.${search.state.value}`) }}
      </p>
      <p
        v-else-if="search.state.value === 'loading' && search.count.value === 0"
        class="px-2 py-2 text-sm txt-secondary"
      >
        {{ $t('projects.search.loading') }}
      </p>
      <p
        v-else-if="search.count.value === 0"
        class="px-2 py-2 text-sm txt-secondary"
        data-testid="text-project-search-nothing"
      >
        {{ $t('projects.search.nothing') }}
      </p>
      <ProjectSearchResults
        v-else
        :class="{ 'opacity-60': search.state.value === 'loading' }"
        :found="search.found.value"
        :loading-more="search.loadingMore.value"
        :more-failed="search.moreFailed.value"
        @open-chat="(chatId, messageId) => leave(() => emit('openChat', chatId, messageId))"
        @open-item="(item) => leave(() => emit('openItem', item))"
        @open-file="(fileId) => leave(() => emit('openFile', fileId))"
        @more="search.more"
      />
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, toRef, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import ProjectSearchResults from './ProjectSearchResults.vue'
import { useProjectSearch } from '@/composables/useProjectSearch'
import type { SearchItemHit } from '@/services/api/projectSearchApi'

/**
 * The search field of a project page: what was said in its chats, what is
 * on its board, its files by name. What was typed stays after a result is
 * opened, so the next one is a click away.
 */
const props = defineProps<{ projectId: string }>()
const emit = defineEmits<{
  openChat: [chatId: number, messageId?: number]
  openItem: [item: SearchItemHit]
  openFile: [fileId: number]
}>()

const { t } = useI18n()
const panelId = useId()
const root = ref<HTMLElement | null>(null)
const field = ref<HTMLInputElement | null>(null)
const open = ref(false)

const search = useProjectSearch(toRef(() => props.projectId))

const shown = computed(() => open.value && search.state.value !== 'idle')
const status = computed(() => {
  if (!shown.value || search.state.value !== 'ready') return ''
  const n = search.count.value
  return n === 0 ? t('projects.search.nothing') : t('projects.search.count', { n }, n)
})

/**
 * The list closes before its row acts, so the place that opens can take the
 * keyboard. What opens over the page gives it back to the field, not to a
 * row that is gone.
 */
function leave(go: () => void): void {
  field.value?.focus({ preventScroll: true })
  open.value = false
  go()
}

function onEnter(): void {
  open.value = true
  void search.run()
}

/** The first Escape closes the list and keeps the words. */
function onEscape(event: KeyboardEvent): void {
  if (!shown.value) return
  event.preventDefault()
  event.stopPropagation()
  field.value?.focus()
  open.value = false
}

/** Up and down go through the rows; up from the first is back in the field. */
function step(by: 1 | -1): void {
  if (!shown.value) {
    open.value = true
    return
  }
  const rows = [...(root.value?.querySelectorAll<HTMLElement>('[data-search-row]') ?? [])]
  const at = rows.indexOf(document.activeElement as HTMLElement)
  if (at + by < 0) field.value?.focus()
  else rows[Math.min(rows.length - 1, at + by)]?.focus()
}

/** Safari gives a pressed button no focus: the press must not look like leaving. */
let pressing = false
function onPanelPress(): void {
  pressing = true
  setTimeout(() => (pressing = false))
}

function onFocusOut(event: FocusEvent): void {
  const to = event.relatedTarget
  if (pressing || (to instanceof Node && root.value?.contains(to))) return
  // Without a target the window lost the focus, or a click outside follows.
  if (to instanceof Node) open.value = false
}

function onPointerDown(event: PointerEvent): void {
  if (event.target instanceof Node && !root.value?.contains(event.target)) open.value = false
}

onMounted(() => document.addEventListener('pointerdown', onPointerDown))
onBeforeUnmount(() => document.removeEventListener('pointerdown', onPointerDown))

defineExpose({ focus: () => field.value?.focus() })
</script>
