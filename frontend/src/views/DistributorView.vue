<template>
  <MainLayout data-testid="view-distributor">
    <div class="min-h-screen overflow-x-hidden bg-chat px-3 py-4 sm:p-4 md:p-8">
      <div class="mx-auto w-full max-w-[100rem]">
        <PageHeader
          :title="$t('nav.myPartners')"
          :subtitle="$t('salesPartners.distributor.subtitle')"
        >
          <template #icon>
            <BuildingStorefrontIcon class="w-5 h-5" />
          </template>
        </PageHeader>

        <PartnerLoadState :loading="loading" :error="error" test-id="distributor" @retry="load">
          <EmptyState
            v-if="!overview || overview.partners.length === 0"
            :title="$t('salesPartners.distributor.empty')"
            :hint="$t('salesPartners.distributor.emptyHint')"
            test-id="distributor-empty"
          />
          <div v-else class="space-y-6">
            <dl class="grid grid-cols-1 sm:grid-cols-3 gap-3" data-testid="distributor-totals">
              <div
                v-for="total in totals"
                :key="total.key"
                class="surface-card rounded-2xl p-4 sm:p-5"
                :data-testid="`distributor-total-${total.key}`"
              >
                <dt class="text-sm txt-secondary">{{ total.label }}</dt>
                <dd class="mt-1 text-2xl font-semibold txt-primary tabular-nums">
                  {{ total.value }}
                </dd>
              </div>
            </dl>

            <div class="surface-card rounded-2xl p-4 sm:p-6">
              <div class="overflow-x-auto table-stack">
                <table class="w-full" data-testid="table-distributor-partners">
                  <thead>
                    <tr class="border-b border-light-border/30 dark:border-dark-border/20">
                      <th :class="headClass">{{ $t('salesPartners.columns.partner') }}</th>
                      <th :class="headClass">{{ $t('admin.users.status') }}</th>
                      <th :class="headClass">{{ $t('salesPartners.columns.customers') }}</th>
                      <th :class="headClass">
                        {{ $t('salesPartners.columns.activeCustomers') }}
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="partner in overview.partners"
                      :key="partner.slug"
                      class="border-b border-light-border/30 dark:border-dark-border/20"
                      :data-testid="`row-distributor-partner-${partner.slug}`"
                    >
                      <td class="py-3 px-3">
                        <p class="txt-primary font-medium break-words">{{ partner.name }}</p>
                        <p class="text-xs txt-secondary font-mono break-all">{{ partner.slug }}</p>
                      </td>
                      <td class="py-3 px-3" :data-label="$t('admin.users.status')">
                        <PartnerStatusPill :status="partner.status" />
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
                      >
                        {{ partner.activeCustomers }}
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <p class="mt-4 text-xs txt-secondary" data-testid="distributor-note">
                {{ $t('salesPartners.distributor.note', { days: overview.activeDays }) }}
              </p>
            </div>
          </div>
        </PartnerLoadState>
      </div>
    </div>
  </MainLayout>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { BuildingStorefrontIcon } from '@heroicons/vue/24/outline'
import MainLayout from '@/components/MainLayout.vue'
import PageHeader from '@/components/PageHeader.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import PartnerLoadState from '@/components/sales-partners/PartnerLoadState.vue'
import PartnerStatusPill from '@/components/sales-partners/PartnerStatusPill.vue'
import { salesPartnersApi, type DistributorOverview } from '@/services/api/salesPartnersApi'

/**
 * A distributor's partners in numbers. The server sends counts only, and the
 * page has nothing to open: the accounts stay with each partner.
 */
const { t } = useI18n()

const overview = ref<DistributorOverview | null>(null)
const loading = ref(true)
const error = ref('')

const headClass = 'text-left py-2 px-3 text-sm font-medium txt-secondary'

const totals = computed(() => {
  const sums = overview.value?.totals
  if (!sums) return []
  return [
    { key: 'partners', label: t('salesPartners.columns.partners'), value: sums.partners },
    {
      key: 'customers',
      label: t('salesPartners.columns.customers'),
      value: sums.customers,
    },
    {
      key: 'active-customers',
      label: t('salesPartners.columns.activeCustomers'),
      value: sums.activeCustomers,
    },
  ]
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    overview.value = await salesPartnersApi.distributorOverview()
  } catch {
    error.value = t('salesPartners.distributor.loadFailed')
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>
