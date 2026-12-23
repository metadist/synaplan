<template>
  <section
    class="surface-card rounded-2xl p-4 sm:p-6 space-y-4"
    :aria-label="title"
    data-testid="panel-partner-people"
  >
    <div class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 class="type-section txt-primary break-words">{{ title }}</h2>
        <p class="text-xs txt-secondary font-mono break-all">{{ partner.slug }}</p>
      </div>
      <button
        type="button"
        class="icon-ghost p-2"
        :aria-label="$t('common.close')"
        :title="$t('common.close')"
        data-testid="btn-partner-people-close"
        @click="emit('close')"
      >
        <XMarkIcon class="w-5 h-5" aria-hidden="true" />
      </button>
    </div>

    <p
      v-if="partner.status === 'paused'"
      class="text-xs bg-[var(--status-warning-muted)] text-[var(--status-warning-text)] rounded px-2 py-1"
      data-testid="hint-partner-paused"
    >
      {{ $t('salesPartners.admin.peoplePanel.pausedHint') }}
    </p>

    <SalesPartnerAddPerson :partner-id="partner.id" @added="changed" />

    <PartnerLoadState
      :loading="loading"
      :error="error"
      test-id="partner-people"
      bare
      @retry="load()"
    >
      <EmptyState
        v-if="total === 0"
        bare
        :title="$t('salesPartners.admin.peoplePanel.empty')"
        test-id="partner-people-empty"
      />
      <template v-else>
        <PartnerPeopleTable :users="people">
          <template #actions="{ index }">
            <div class="inline-flex flex-wrap items-center justify-end gap-1">
              <button
                type="button"
                class="btn-secondary px-4 py-2.5 text-sm font-medium"
                :data-testid="`btn-partner-person-role-${people[index].id}`"
                @click="changeRole(people[index])"
              >
                {{
                  people[index].role === 'manager'
                    ? $t('salesPartners.admin.peoplePanel.makeCustomer')
                    : $t('salesPartners.admin.peoplePanel.makeManager')
                }}
              </button>
              <button
                v-if="people[index].via !== SIGN_IN_DOOR"
                type="button"
                class="icon-ghost icon-ghost--danger p-2 rounded-xl text-sm"
                :data-testid="`btn-partner-person-remove-${people[index].id}`"
                @click="takeOut(people[index])"
              >
                {{ $t('salesPartners.admin.peoplePanel.takeOut') }}
              </button>
            </div>
          </template>
        </PartnerPeopleTable>
        <p v-if="hasSignInAccounts" class="text-xs txt-secondary" data-testid="hint-partner-oidc">
          {{ $t('salesPartners.admin.peoplePanel.oidcHint') }}
        </p>
        <PartnerPager
          :page="page"
          :total="total"
          :per-page="perPage"
          @update:page="(target: number) => load(target)"
        />
      </template>
    </PartnerLoadState>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { usePartnerRefusal } from '@/composables/usePartnerRefusal'
import {
  PARTNER_PEOPLE_PER_PAGE,
  pageWithinRange,
  salesPartnersApi,
  type SalesPartner,
  type SalesPartnerPerson,
} from '@/services/api/salesPartnersApi'
import PartnerLoadState from './PartnerLoadState.vue'
import PartnerPager from './PartnerPager.vue'
import PartnerPeopleTable from './PartnerPeopleTable.vue'
import SalesPartnerAddPerson from './SalesPartnerAddPerson.vue'

/** An account the partner's own sign-in made belongs to it and is not taken out here. */
const SIGN_IN_DOOR = 'oidc'

/** The accounts of one partner, for an administrator: roles, adding, taking out. */
const props = defineProps<{ partner: SalesPartner }>()
const emit = defineEmits<{ close: []; changed: [] }>()

const { t } = useI18n()
const dialog = useDialog()
const { success, error: showError } = useNotification()
const refusalText = usePartnerRefusal()

const people = ref<SalesPartnerPerson[]>([])
const total = ref(0)
const page = ref(1)
const perPage = ref(PARTNER_PEOPLE_PER_PAGE)
const loading = ref(true)
const error = ref('')
let request = 0

const title = computed(() =>
  t('salesPartners.admin.peoplePanel.title', { name: props.partner.name })
)
const hasSignInAccounts = computed(() => people.value.some((p) => p.via === SIGN_IN_DOOR))

/** `quiet` keeps the table on screen while it refreshes after a change. */
async function load(target: number = page.value, quiet = false) {
  const current = ++request
  if (!quiet) {
    loading.value = true
    error.value = ''
  }
  try {
    const data = await pageWithinRange(
      (at) => salesPartnersApi.people(props.partner.id, at),
      target
    )
    if (current !== request) return
    people.value = data.users
    total.value = data.total
    page.value = data.page
    perPage.value = data.perPage
  } catch {
    if (current !== request) return
    if (quiet) {
      showError(t('salesPartners.admin.peoplePanel.loadFailed'))
    } else {
      error.value = t('salesPartners.admin.peoplePanel.loadFailed')
    }
  } finally {
    if (current === request) loading.value = false
  }
}

/** The list and the partner's numbers in the table above both moved. */
async function changed() {
  emit('changed')
  await load(page.value, true)
}

async function changeRole(person: SalesPartnerPerson) {
  const makeManager = person.role !== 'manager'
  // An administrator may take any manager role back, but the partner's
  // sign-in and the environment give theirs again at their next turn.
  const returns = !makeManager && person.roleVia !== null && person.roleVia !== 'admin'
  if (makeManager || returns) {
    const names = { email: person.email, partner: props.partner.name }
    const confirmed = await dialog.confirm({
      title: makeManager
        ? t('salesPartners.admin.peoplePanel.makeManagerTitle')
        : t('salesPartners.admin.peoplePanel.makeCustomerTitle'),
      message: makeManager
        ? t('salesPartners.admin.peoplePanel.makeManagerMessage', names)
        : t('salesPartners.admin.peoplePanel.makeCustomerReturns', names),
      confirmText: makeManager
        ? t('salesPartners.admin.peoplePanel.makeManager')
        : t('salesPartners.admin.peoplePanel.makeCustomer'),
    })
    if (!confirmed) return
  }
  try {
    await salesPartnersApi.putPerson(
      props.partner.id,
      person.email,
      makeManager ? 'manager' : 'customer'
    )
    success(
      makeManager
        ? t('salesPartners.admin.peoplePanel.madeManager', { email: person.email })
        : t('salesPartners.admin.peoplePanel.madeCustomer', { email: person.email })
    )
    await changed()
  } catch (failure) {
    showError(refusalText(failure))
  }
}

async function takeOut(person: SalesPartnerPerson) {
  const confirmed = await dialog.confirm({
    title: t('salesPartners.admin.peoplePanel.takeOutTitle'),
    message: t('salesPartners.admin.peoplePanel.takeOutMessage', {
      email: person.email,
      partner: props.partner.name,
    }),
    confirmText: t('salesPartners.admin.peoplePanel.takeOut'),
    danger: true,
  })
  if (!confirmed) return
  try {
    await salesPartnersApi.removePerson(props.partner.id, person.id)
    success(t('salesPartners.admin.peoplePanel.takenOut', { email: person.email }))
    if (people.value.length === 1 && page.value > 1) page.value -= 1
    await changed()
  } catch (failure) {
    showError(refusalText(failure))
  }
}

watch(
  () => props.partner.id,
  () => load(1),
  { immediate: true }
)
</script>
