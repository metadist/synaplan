<template>
  <nav
    v-if="pages > 1"
    class="flex items-center justify-center gap-2 mt-6"
    :aria-label="$t('salesPartners.pager.label')"
    data-testid="pager-partner-people"
  >
    <button
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
      :disabled="page <= 1"
      :aria-label="$t('common.previous')"
      :title="$t('common.previous')"
      data-testid="btn-partner-people-prev"
      @click="emit('update:page', page - 1)"
    >
      <ChevronLeftIcon class="w-5 h-5" aria-hidden="true" />
    </button>
    <span class="px-2 text-sm txt-primary" data-testid="text-partner-people-page">
      {{ $t('salesPartners.pager.position', { page, pages }) }}
    </span>
    <button
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
      :disabled="page >= pages"
      :aria-label="$t('common.next')"
      :title="$t('common.next')"
      data-testid="btn-partner-people-next"
      @click="emit('update:page', page + 1)"
    >
      <ChevronRightIcon class="w-5 h-5" aria-hidden="true" />
    </button>
  </nav>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

/** Previous and next for a paged people list. Absent while one page holds everything. */
const props = defineProps<{ page: number; total: number; perPage: number }>()
const emit = defineEmits<{ 'update:page': [page: number] }>()

const pages = computed(() => (props.perPage > 0 ? Math.ceil(props.total / props.perPage) : 1))
</script>
