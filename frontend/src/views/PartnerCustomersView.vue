<template>
  <MainLayout data-testid="view-partner-customers">
    <div class="min-h-screen overflow-x-hidden bg-chat px-3 py-4 sm:p-4 md:p-8">
      <div class="mx-auto w-full max-w-[100rem]">
        <PageHeader :title="$t('nav.myCustomers')" :subtitle="$t('salesPartners.manager.subtitle')">
          <template #icon>
            <UsersIcon class="w-5 h-5" />
          </template>
        </PageHeader>

        <PartnerLoadState
          :loading="loading"
          :error="error"
          test-id="partner-customers"
          @retry="load()"
        >
          <div v-if="customers" class="space-y-4">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <h2 class="type-section txt-primary break-words" data-testid="text-partner-name">
                {{ customers.partner.name }}
              </h2>
              <PartnerStatusPill :status="customers.partner.status" />
              <span class="text-sm txt-secondary tabular-nums" data-testid="text-partner-total">
                {{ $t('salesPartners.manager.total', { count: customers.total }) }}
              </span>
            </div>
            <p class="text-sm txt-secondary" data-testid="text-partner-customers-read-only">
              {{ $t('salesPartners.manager.readOnly') }}
            </p>

            <EmptyState
              v-if="customers.total === 0"
              :title="$t('salesPartners.manager.empty')"
              test-id="partner-customers-empty"
            />
            <div v-else class="surface-card rounded-2xl p-4 sm:p-6">
              <PartnerPeopleTable :users="customers.users" />
              <PartnerPager
                :page="customers.page"
                :total="customers.total"
                :per-page="customers.perPage"
                @update:page="load"
              />
            </div>
          </div>
        </PartnerLoadState>
      </div>
    </div>
  </MainLayout>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { UsersIcon } from '@heroicons/vue/24/outline'
import MainLayout from '@/components/MainLayout.vue'
import PageHeader from '@/components/PageHeader.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import PartnerLoadState from '@/components/sales-partners/PartnerLoadState.vue'
import PartnerPager from '@/components/sales-partners/PartnerPager.vue'
import PartnerPeopleTable from '@/components/sales-partners/PartnerPeopleTable.vue'
import PartnerStatusPill from '@/components/sales-partners/PartnerStatusPill.vue'
import {
  pageWithinRange,
  salesPartnersApi,
  type PartnerCustomersPage,
} from '@/services/api/salesPartnersApi'

/**
 * The customers of the partner the signed-in account manages. Read only:
 * the list carries no account id and the page offers no action.
 */
const { t } = useI18n()

const customers = ref<PartnerCustomersPage | null>(null)
const loading = ref(true)
const error = ref('')

async function load(page = 1) {
  loading.value = true
  error.value = ''
  try {
    customers.value = await pageWithinRange((at) => salesPartnersApi.customers(at), page)
  } catch {
    error.value = t('salesPartners.manager.loadFailed')
  } finally {
    loading.value = false
  }
}

onMounted(() => load())
</script>
