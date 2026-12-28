<template>
  <ul ref="list">
    <template v-for="row in shown" :key="row.id">
      <slot :row="row" />
    </template>
    <li v-if="shown.length < rows.length">
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-project-rows-all"
        @click="showAll"
      >
        {{
          partial
            ? $t('projects.items.showAll')
            : $t('projects.overview.showAll', { count: rows.length })
        }}
      </button>
    </li>
  </ul>
</template>

<script setup lang="ts" generic="Row extends { id: string | number }">
import { computed, nextTick, ref, watch } from 'vue'

/**
 * The rows of one group, each a `<li>` from the slot. A long group starts
 * with its first rows and a button for all of them: a project has no limit,
 * and thousands of rows drawn at once would hold up the page.
 */
const props = defineProps<{
  rows: Row[]
  /** Rows that must be on the page, as what was just added: a long group opens for them. */
  wanted?: Row['id'][]
  /** More rows may still come: the button then names no number. */
  partial?: boolean
}>()
defineSlots<{ default(slot: { row: Row }): unknown }>()

/** A group longer than this starts short. */
const SHORT = 100

const whole = ref(false)
const shown = computed(() => (whole.value ? props.rows : props.rows.slice(0, SHORT)))

watch(
  () => props.wanted,
  (ids) => {
    if (ids && props.rows.slice(SHORT).some((row) => ids.includes(row.id))) whole.value = true
  },
  { immediate: true }
)

const list = ref<HTMLElement | null>(null)

/** The button leaves: the keyboard goes on at the first row it brought. */
async function showAll(): Promise<void> {
  whole.value = true
  await nextTick()
  const next = list.value?.children[SHORT]
  if (!(next instanceof HTMLElement)) return
  next.tabIndex = -1
  next.focus({ preventScroll: true })
}
</script>
