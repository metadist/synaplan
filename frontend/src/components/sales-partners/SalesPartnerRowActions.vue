<template>
  <div class="flex flex-wrap items-center justify-end gap-1">
    <button
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-1.5"
      :aria-expanded="peopleOpen"
      :data-testid="`btn-sales-partner-people-${partner.id}`"
      @click="emit('people')"
    >
      <UsersIcon class="w-4 h-4" aria-hidden="true" />
      {{ $t('salesPartners.admin.people') }}
    </button>
    <template v-if="!partner.locked">
      <button
        type="button"
        class="icon-ghost p-2"
        :title="$t('common.edit')"
        :aria-label="$t('common.edit')"
        :data-testid="`btn-sales-partner-edit-${partner.id}`"
        @click="emit('edit')"
      >
        <PencilSquareIcon class="w-5 h-5" aria-hidden="true" />
      </button>
      <button
        type="button"
        class="icon-ghost p-2"
        :title="toggleLabel"
        :aria-label="toggleLabel"
        :data-testid="`btn-sales-partner-toggle-${partner.id}`"
        @click="emit('toggle')"
      >
        <component :is="partner.status === 'active' ? PauseIcon : PlayIcon" class="w-5 h-5" />
      </button>
      <button
        type="button"
        class="icon-ghost icon-ghost--danger p-2"
        :title="$t('common.remove')"
        :aria-label="$t('common.remove')"
        :data-testid="`btn-sales-partner-remove-${partner.id}`"
        @click="emit('remove')"
      >
        <TrashIcon class="w-5 h-5" aria-hidden="true" />
      </button>
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  PauseIcon,
  PencilSquareIcon,
  PlayIcon,
  TrashIcon,
  UsersIcon,
} from '@heroicons/vue/24/outline'
import type { SalesPartner } from '@/services/api/salesPartnersApi'

/**
 * What an administrator can do with one partner. A partner the environment
 * names is read only: its people are all this row offers.
 */
const props = defineProps<{
  partner: SalesPartner
  /** The people of this partner are open below the table. */
  peopleOpen: boolean
}>()

const emit = defineEmits<{ edit: []; toggle: []; people: []; remove: [] }>()

const { t } = useI18n()

const toggleLabel = computed(() =>
  props.partner.status === 'active'
    ? t('salesPartners.admin.pause')
    : t('salesPartners.admin.resume')
)
</script>
