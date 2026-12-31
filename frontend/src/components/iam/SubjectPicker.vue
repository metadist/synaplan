<template>
  <div
    ref="root"
    class="relative min-w-0"
    data-testid="iam-subject-picker"
    @focusout="onFocusOut"
    @keydown.tab.exact="onTab"
  >
    <input
      id="iam-subject-search"
      ref="input"
      v-model="query"
      type="search"
      autocomplete="off"
      class="w-full px-3 py-2 text-sm rounded-xl border border-light-border/30 dark:border-dark-border/8 bg-[var(--bg-card)] txt-primary min-h-[42px]"
      :placeholder="
        personScope === 'everyone'
          ? $t('iam.dialog.searchPlaceholder')
          : $t('iam.dialog.searchPlaceholderSharedGroup')
      "
      :aria-expanded="panelOpen"
      aria-controls="iam-subject-results"
      data-testid="input-iam-subject-search"
      @focus="focused = true"
      @input="focused = true"
    />
    <div
      v-if="panelOpen"
      id="iam-subject-results"
      class="dropdown-panel absolute left-0 right-0 top-full mt-1 z-40 max-h-56 overflow-y-auto scroll-thin"
      data-testid="list-iam-subjects"
      @mousedown.prevent
    >
      <p
        v-if="searchError"
        class="px-3 py-2 text-sm txt-secondary"
        data-testid="text-iam-search-failed"
      >
        {{ $t('iam.dialog.searchFailed') }}
        <button
          type="button"
          class="btn-secondary ml-2 px-3 py-1.5 rounded-xl text-sm font-medium"
          data-testid="btn-iam-search-retry"
          @click="load"
        >
          {{ $t('iam.dialog.tryAgain') }}
        </button>
      </p>
      <p
        v-else-if="loaded && subjects.length === 0 && query.trim() !== ''"
        class="px-3 py-2 text-sm txt-secondary"
        data-testid="text-iam-no-matches"
      >
        {{
          personScope === 'everyone'
            ? $t('iam.dialog.noMatches')
            : $t('iam.dialog.noMatchesSharedGroup')
        }}
      </p>
      <ul v-else class="space-y-0.5">
        <li v-for="subject in subjects" :key="`${subject.type}-${subject.id}`">
          <button
            type="button"
            class="dropdown-item w-full"
            :class="isSelected(subject) ? 'dropdown-item--active' : ''"
            :data-testid="`btn-iam-subject-${subject.type}-${subject.id}`"
            @click="select(subject)"
          >
            <span class="min-w-0">
              <span class="font-medium block truncate">{{ label(subject) }}</span>
              <span v-if="subject.email" class="block text-xs txt-secondary truncate">{{
                subject.email
              }}</span>
            </span>
            <span v-if="subject.type !== 'everyone'" class="text-xs txt-secondary shrink-0 ml-auto">
              {{ $t(`iam.dialog.subjectType.${subject.type}`) }}
            </span>
          </button>
        </li>
      </ul>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { iamApi, type IamSubject } from '@/services/api/iamApi'

const props = withDefaults(
  defineProps<{
    modelValue: IamSubject | null
    active?: boolean
    /** Whether "everyone" is among the suggestions. */
    everyone?: boolean
  }>(),
  { everyone: true }
)

const emit = defineEmits<{
  'update:modelValue': [value: IamSubject | null]
  open: [value: boolean]
}>()

const { t } = useI18n()
const query = ref('')
const subjects = ref<IamSubject[]>([])
const personScope = ref<'shared-group' | 'everyone'>('shared-group')
const loaded = ref(false)
const searchError = ref(false)
const focused = ref(false)
const root = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
let timer: ReturnType<typeof setTimeout> | null = null

const panelOpen = computed(() => focused.value && (props.active === undefined || props.active))

watch(panelOpen, (open) => emit('open', open))

const hasFocus = () => root.value?.contains(document.activeElement) === true

const load = async () => {
  let hadFocus = false
  try {
    const result = await iamApi.searchSubjects(query.value).finally(() => (hadFocus = hasFocus()))
    subjects.value = result.subjects.filter((one) => props.everyone || one.type !== 'everyone')
    personScope.value = result.personScope
    searchError.value = false
  } catch {
    subjects.value = []
    searchError.value = true
  } finally {
    loaded.value = true
  }
  // The suggestion the keyboard was on may be gone with the new list.
  await nextTick()
  if (hadFocus && !hasFocus()) input.value?.focus()
}

watch(
  () => [query.value, props.active],
  () => {
    if (props.active === false) return
    if (timer) clearTimeout(timer)
    timer = setTimeout(() => {
      void load()
    }, 250)
  },
  { immediate: true }
)

watch(query, (value) => {
  if (props.modelValue && value !== label(props.modelValue)) {
    emit('update:modelValue', null)
  }
})

watch(
  () => props.modelValue,
  (value) => {
    if (value) {
      query.value = label(value)
      focused.value = false
    }
  }
)

/** The keyboard went on to something else: the list no longer covers it. */
const onFocusOut = (event: FocusEvent) => {
  const next = event.relatedTarget as Node | null
  if (next && !root.value?.contains(next)) focused.value = false
}

/**
 * Tab past the last suggestion. The list closes first and the focus goes back
 * to the field, so the browser moves on to what follows it: closed after the
 * move, the list would take the place the browser counts from with it, and
 * what it covers would be skipped.
 */
const onTab = () => {
  if (!panelOpen.value) return
  const stops = root.value?.querySelectorAll<HTMLElement>('input, button')
  if (!stops || document.activeElement !== stops[stops.length - 1]) return
  input.value?.focus()
  focused.value = false
}

const onDocumentClick = (event: MouseEvent) => {
  if (root.value && !root.value.contains(event.target as Node)) {
    focused.value = false
  }
}

// Capture phase: the open list takes Escape before the dialog around it does.
const onDocumentKeydown = (event: KeyboardEvent) => {
  if (event.key !== 'Escape' || !panelOpen.value) return
  event.preventDefault()
  focused.value = false
}

if (typeof document !== 'undefined') {
  document.addEventListener('mousedown', onDocumentClick)
  document.addEventListener('keydown', onDocumentKeydown, true)
}

onUnmounted(() => {
  if (timer) clearTimeout(timer)
  document.removeEventListener('mousedown', onDocumentClick)
  document.removeEventListener('keydown', onDocumentKeydown, true)
})

const label = (subject: IamSubject) => {
  if (subject.type === 'everyone') return t('iam.everyone')
  return subject.name || subject.email || String(subject.id)
}

const isSelected = (subject: IamSubject) =>
  props.modelValue?.type === subject.type && props.modelValue.id === subject.id

const select = (subject: IamSubject) => {
  emit('update:modelValue', subject)
  query.value = label(subject)
  // A suggestion picked with the keyboard unmounts under the focus. Put it
  // back on the field; the list stays closed until the person types again.
  input.value?.focus()
  focused.value = false
}

const resetQuery = () => {
  query.value = ''
  focused.value = false
}

defineExpose({ resetQuery })
</script>
