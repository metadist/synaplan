<template>
  <div class="surface-card rounded-2xl p-4 sm:p-6">
    <div class="overflow-x-auto table-stack">
      <table class="w-full" data-testid="table-sales-partners">
        <thead>
          <tr class="border-b border-light-border/30 dark:border-dark-border/20">
            <th :class="headClass">{{ $t('salesPartners.columns.partner') }}</th>
            <th :class="headClass">{{ $t('admin.users.status') }}</th>
            <th :class="headClass">{{ $t('salesPartners.columns.distributor') }}</th>
            <th :class="headClass">{{ $t('salesPartners.columns.signIn') }}</th>
            <th :class="headClass">{{ $t('salesPartners.columns.customers') }}</th>
            <th :class="headClass" :title="activeHint">
              {{ $t('salesPartners.columns.activeCustomers') }}
            </th>
            <th :class="headClass">{{ $t('salesPartners.columns.managers') }}</th>
            <th class="text-right py-2 px-3 text-sm font-medium txt-secondary">
              {{ $t('common.actions') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="partner in partners"
            :key="partner.id"
            class="border-b border-light-border/30 dark:border-dark-border/20"
            :class="selectedId === partner.id ? 'bg-black/5 dark:bg-white/5' : ''"
            :data-testid="`row-sales-partner-${partner.id}`"
            :data-locked="partner.locked ? 'true' : undefined"
          >
            <td class="py-3 px-3">
              <div class="min-w-0">
                <p class="txt-primary font-medium break-words">{{ partner.name }}</p>
                <p class="text-xs txt-secondary font-mono break-all">{{ partner.slug }}</p>
                <p
                  v-if="partner.locked"
                  class="inline-flex items-start gap-1.5 text-left text-xs font-normal bg-[var(--status-warning-muted)] text-[var(--status-warning-text)] rounded px-2 py-1 mt-1.5"
                  :data-testid="`sales-partner-locked-${partner.id}`"
                >
                  <LockClosedIcon class="w-3.5 h-3.5 mt-0.5 shrink-0" aria-hidden="true" />
                  <span>{{ $t('salesPartners.admin.locked', { key: LOCK_VARIABLE }) }}</span>
                </p>
              </div>
            </td>
            <td class="py-3 px-3" :data-label="$t('admin.users.status')">
              <PartnerStatusPill :status="partner.status" />
            </td>
            <td class="py-3 px-3" :data-label="$t('salesPartners.columns.distributor')">
              <div v-if="partner.distributor" class="min-w-0">
                <span class="block txt-primary text-sm break-all">
                  {{ partner.distributor.email }}
                </span>
                <span
                  v-if="partner.distributor.signsInThrough"
                  class="block text-xs txt-secondary"
                  :data-testid="`sales-partner-distributor-sign-in-${partner.id}`"
                >
                  {{
                    $t('salesPartners.admin.signsInThrough', {
                      slug: partner.distributor.signsInThrough,
                    })
                  }}
                </span>
              </div>
              <span v-else class="txt-secondary text-sm">—</span>
            </td>
            <td class="py-3 px-3" :data-label="$t('salesPartners.columns.signIn')">
              <SalesPartnerSignIn :sign-in="partner.signIn" />
            </td>
            <td
              class="py-3 px-3 txt-primary text-sm tabular-nums"
              :data-label="$t('salesPartners.columns.customers')"
            >
              {{ partner.customers }}
            </td>
            <td
              class="py-3 px-3 txt-primary text-sm tabular-nums"
              :data-label="$t('salesPartners.columns.activeCustomers')"
              :title="activeHint"
            >
              {{ partner.activeCustomers }}
            </td>
            <td
              class="py-3 px-3 txt-primary text-sm tabular-nums"
              :data-label="$t('salesPartners.columns.managers')"
            >
              {{ partner.managers }}
            </td>
            <td class="py-3 px-3 text-right" :data-label="$t('common.actions')">
              <SalesPartnerRowActions
                :partner="partner"
                :people-open="selectedId === partner.id"
                @edit="emit('edit', partner)"
                @toggle="emit('toggle', partner)"
                @people="emit('people', partner)"
                @remove="emit('remove', partner)"
              />
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p class="mt-4 text-xs txt-secondary" data-testid="sales-partners-active-note">
      {{ $t('salesPartners.admin.activeNote', { days: activeDays }) }}
    </p>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { LockClosedIcon } from '@heroicons/vue/24/outline'
import type { SalesPartner } from '@/services/api/salesPartnersApi'
import PartnerStatusPill from './PartnerStatusPill.vue'
import SalesPartnerRowActions from './SalesPartnerRowActions.vue'
import SalesPartnerSignIn from './SalesPartnerSignIn.vue'

/** The environment variable that names partners; a partner it names is read only here. */
const LOCK_VARIABLE = 'PARTNERS'

const props = defineProps<{
  partners: SalesPartner[]
  /** How many days back a customer counts as active. */
  activeDays: number
  /** The partner whose people are open below the table. */
  selectedId: number | null
}>()

const emit = defineEmits<{
  edit: [partner: SalesPartner]
  toggle: [partner: SalesPartner]
  people: [partner: SalesPartner]
  remove: [partner: SalesPartner]
}>()

const { t } = useI18n()

const headClass = 'text-left py-2 px-3 text-sm font-medium txt-secondary'
const activeHint = computed(() => t('salesPartners.activeHint', { days: props.activeDays }))
</script>
