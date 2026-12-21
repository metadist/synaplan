<template>
  <MainLayout data-testid="view-sales-partners">
    <div class="min-h-screen overflow-x-hidden bg-chat px-3 py-4 sm:p-4 md:p-8">
      <div class="mx-auto w-full max-w-[100rem]">
        <PageHeader
          :title="$t('nav.adminSalesPartners')"
          :subtitle="$t('salesPartners.admin.subtitle')"
        >
          <template #icon>
            <BuildingStorefrontIcon class="w-5 h-5" />
          </template>
          <template v-if="partners.length > 0" #actions>
            <button
              type="button"
              class="btn-primary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2"
              data-testid="btn-sales-partner-add"
              @click="openForm(null)"
            >
              <PlusIcon class="w-4 h-4" aria-hidden="true" />
              {{ $t('salesPartners.admin.add') }}
            </button>
          </template>
        </PageHeader>

        <PartnerLoadState
          :loading="loading"
          :error="error"
          test-id="sales-partners"
          @retry="load()"
        >
          <EmptyState
            v-if="partners.length === 0"
            :title="$t('salesPartners.admin.empty')"
            :hint="$t('salesPartners.admin.emptyHint')"
            :action-label="$t('salesPartners.admin.add')"
            test-id="sales-partners-empty"
            action-test-id="btn-sales-partners-empty-add"
            @action="openForm(null)"
          />
          <div v-else class="space-y-6">
            <SalesPartnerTable
              :partners="partners"
              :active-days="activeDays"
              :selected-id="selectedId"
              @edit="openForm"
              @toggle="toggle"
              @people="togglePeople"
              @remove="remove"
            />
            <div v-if="selected" ref="peoplePanel">
              <SalesPartnerPeoplePanel
                :key="selected.id"
                :partner="selected"
                @close="selectedId = null"
                @changed="load(true)"
              />
            </div>
          </div>
        </PartnerLoadState>

        <SalesPartnerFormDialog
          :open="formOpen"
          :partner="editing"
          @close="formOpen = false"
          @saved="load(true)"
        />
      </div>
    </div>
  </MainLayout>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { BuildingStorefrontIcon, PlusIcon } from '@heroicons/vue/24/outline'
import MainLayout from '@/components/MainLayout.vue'
import PageHeader from '@/components/PageHeader.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import PartnerLoadState from '@/components/sales-partners/PartnerLoadState.vue'
import SalesPartnerFormDialog from '@/components/sales-partners/SalesPartnerFormDialog.vue'
import SalesPartnerPeoplePanel from '@/components/sales-partners/SalesPartnerPeoplePanel.vue'
import SalesPartnerTable from '@/components/sales-partners/SalesPartnerTable.vue'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { usePartnerRefusal } from '@/composables/usePartnerRefusal'
import { salesPartnersApi, type SalesPartner } from '@/services/api/salesPartnersApi'

/**
 * The sales-partner registry for an administrator: who sells this install,
 * under which distributor, and which accounts each partner brought. The
 * federation page ("Partners") is another page.
 */
const { t } = useI18n()
const dialog = useDialog()
const { success, error: showError } = useNotification()
const refusalText = usePartnerRefusal()

const partners = ref<SalesPartner[]>([])
const activeDays = ref(0)
const loading = ref(true)
const error = ref('')
const selectedId = ref<number | null>(null)
const formOpen = ref(false)
const editing = ref<SalesPartner | null>(null)
const peoplePanel = ref<HTMLElement | null>(null)

const selected = computed(
  () => partners.value.find((partner) => partner.id === selectedId.value) ?? null
)

/**
 * `quiet` refreshes the numbers after a change without replacing the page by
 * a spinner. Two changes in a row start two refreshes: only the answer to the
 * last one is shown, so an older list never comes back over a newer one.
 */
let request = 0
async function load(quiet = false) {
  const current = ++request
  if (!quiet) {
    loading.value = true
    error.value = ''
  }
  try {
    const data = await salesPartnersApi.list()
    if (current !== request) return
    partners.value = data.partners
    activeDays.value = data.activeDays
  } catch {
    if (current !== request) return
    if (quiet) {
      showError(t('salesPartners.admin.loadFailed'))
    } else {
      error.value = t('salesPartners.admin.loadFailed')
    }
  } finally {
    if (current === request) loading.value = false
  }
}

function openForm(partner: SalesPartner | null) {
  editing.value = partner
  formOpen.value = true
}

async function togglePeople(partner: SalesPartner) {
  selectedId.value = selectedId.value === partner.id ? null : partner.id
  await nextTick()
  peoplePanel.value?.scrollIntoView?.({ block: 'nearest' })
}

async function toggle(partner: SalesPartner) {
  const pause = partner.status === 'active'
  if (pause) {
    const confirmed = await dialog.confirm({
      title: t('salesPartners.admin.pauseTitle'),
      message: t('salesPartners.admin.pauseMessage', { name: partner.name }),
      confirmText: t('salesPartners.admin.pause'),
    })
    if (!confirmed) return
  }
  try {
    await salesPartnersApi.update(partner.id, { status: pause ? 'paused' : 'active' })
    success(
      pause
        ? t('salesPartners.admin.paused', { name: partner.name })
        : t('salesPartners.admin.resumed', { name: partner.name })
    )
    await load(true)
  } catch (failure) {
    showError(refusalText(failure))
  }
}

async function remove(partner: SalesPartner) {
  const confirmed = await dialog.confirm({
    title: t('salesPartners.admin.removeTitle'),
    message: t('salesPartners.admin.removeMessage', { name: partner.name }),
    confirmText: t('common.remove'),
    danger: true,
  })
  if (!confirmed) return
  try {
    await salesPartnersApi.remove(partner.id)
    success(t('salesPartners.admin.removed', { name: partner.name }))
    if (selectedId.value === partner.id) selectedId.value = null
    await load(true)
  } catch (failure) {
    showError(refusalText(failure))
  }
}

onMounted(() => load())
</script>
