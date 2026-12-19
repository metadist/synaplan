<template>
  <Teleport :to="teleportTarget">
    <div
      v-if="open"
      class="modal-overlay fixed inset-0 bg-black/50 z-[10000] flex items-center justify-center p-2 sm:p-4"
      @click.self="close"
    >
      <div
        ref="panel"
        class="modal-panel surface-card rounded-2xl shadow-2xl max-w-lg w-full overflow-y-auto scroll-thin p-4 sm:p-6 space-y-4"
        role="dialog"
        aria-modal="true"
        :aria-label="title"
        data-testid="modal-sales-partner"
      >
        <h3 class="text-base sm:text-lg font-semibold txt-primary">{{ title }}</h3>

        <form class="space-y-4" novalidate @submit.prevent="submit">
          <div v-if="!partner">
            <label :for="`${uid}-slug`" class="block text-sm txt-primary">
              {{ $t('salesPartners.admin.form.slug') }}
            </label>
            <input
              :id="`${uid}-slug`"
              ref="firstInput"
              v-model="slug"
              type="text"
              maxlength="32"
              autocomplete="off"
              autocapitalize="none"
              spellcheck="false"
              :aria-describedby="`${uid}-slug-hint`"
              :class="inputClass"
              data-testid="input-sales-partner-slug"
            />
            <p :id="`${uid}-slug-hint`" class="text-xs txt-secondary mt-1">
              {{ $t('salesPartners.admin.form.slugHint') }}
            </p>
          </div>

          <div>
            <label :for="`${uid}-name`" class="block text-sm txt-primary">
              {{ $t('salesPartners.people.name') }}
            </label>
            <input
              :id="`${uid}-name`"
              ref="nameInput"
              v-model="name"
              type="text"
              maxlength="128"
              :class="inputClass"
              data-testid="input-sales-partner-name"
            />
          </div>

          <div>
            <label :for="`${uid}-distributor`" class="block text-sm txt-primary">
              {{ $t('salesPartners.admin.form.distributorEmail') }}
            </label>
            <input
              :id="`${uid}-distributor`"
              v-model="distributorEmail"
              type="email"
              maxlength="128"
              autocomplete="off"
              :aria-describedby="`${uid}-distributor-hint`"
              :class="inputClass"
              data-testid="input-sales-partner-distributor"
            />
            <p :id="`${uid}-distributor-hint`" class="text-xs txt-secondary mt-1">
              {{ $t('salesPartners.admin.form.distributorHint') }}
            </p>
          </div>

          <div>
            <label :for="`${uid}-affiliate`" class="block text-sm txt-primary">
              {{ $t('salesPartners.admin.form.affiliateRef') }}
            </label>
            <input
              :id="`${uid}-affiliate`"
              v-model="affiliateRef"
              type="text"
              maxlength="64"
              autocomplete="off"
              spellcheck="false"
              :aria-describedby="`${uid}-affiliate-hint`"
              :class="inputClass"
              data-testid="input-sales-partner-affiliate"
            />
            <p :id="`${uid}-affiliate-hint`" class="text-xs txt-secondary mt-1">
              {{ $t('salesPartners.admin.form.affiliateHint') }}
            </p>
          </div>

          <p
            v-if="error"
            role="alert"
            class="text-sm text-red-600 dark:text-red-400"
            data-testid="text-sales-partner-form-error"
          >
            {{ error }}
          </p>

          <div class="flex flex-wrap justify-end gap-2">
            <button
              type="button"
              class="btn-secondary px-4 py-2.5 text-sm font-medium"
              data-testid="btn-sales-partner-cancel"
              @click="close"
            >
              {{ $t('common.cancel') }}
            </button>
            <button
              type="submit"
              class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="saving"
              data-testid="btn-sales-partner-submit"
            >
              {{ partner ? $t('common.save') : $t('salesPartners.admin.add') }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, toRef, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFullscreenTeleportTarget } from '@/composables/useFullscreenTeleportTarget'
import { useModalFocus } from '@/composables/useModalFocus'
import { useNotification } from '@/composables/useNotification'
import { usePartnerRefusal } from '@/composables/usePartnerRefusal'
import {
  salesPartnersApi,
  type SalesPartner,
  type SalesPartnerChanges,
} from '@/services/api/salesPartnersApi'

/** The server's rule for a slug: lower-case letters, digits and hyphens, 1 to 32. */
const SLUG = /^[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?$/

/** `partner` null adds one; a partner edits its name, distributor and affiliate reference. */
const props = defineProps<{ open: boolean; partner: SalesPartner | null }>()
const emit = defineEmits<{ close: []; saved: [partner: SalesPartner] }>()

const { t } = useI18n()
const { success } = useNotification()
const refusalText = usePartnerRefusal()
const { teleportTarget } = useFullscreenTeleportTarget()
const uid = useId()

const inputClass =
  'mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]'

const slug = ref('')
const name = ref('')
const distributorEmail = ref('')
const affiliateRef = ref('')
const saving = ref(false)
const error = ref('')
const panel = ref<HTMLElement | null>(null)
const firstInput = ref<HTMLInputElement | null>(null)
const nameInput = ref<HTMLInputElement | null>(null)

useModalFocus(panel, toRef(props, 'open'), close)

const title = computed(() =>
  props.partner
    ? t('salesPartners.admin.form.titleEdit', { name: props.partner.name })
    : t('salesPartners.admin.form.titleCreate')
)

watch(
  () => props.open,
  async (open) => {
    if (!open) return
    slug.value = ''
    name.value = props.partner?.name ?? ''
    distributorEmail.value = props.partner?.distributor?.email ?? ''
    affiliateRef.value = props.partner?.affiliateRef ?? ''
    error.value = ''
    await nextTick()
    ;(props.partner ? nameInput.value : firstInput.value)?.focus()
  }
)

function validationError(): string {
  if (!props.partner && !SLUG.test(slug.value.trim())) {
    return t('salesPartners.admin.form.slugInvalid')
  }
  if (!name.value.trim()) {
    return t('salesPartners.admin.form.nameRequired')
  }
  return ''
}

/** Only what the administrator changed: an untouched distributor is not looked up again. */
function changesTo(partner: SalesPartner): SalesPartnerChanges {
  const changes: SalesPartnerChanges = {}
  if (name.value.trim() !== partner.name) {
    changes.name = name.value.trim()
  }
  if (distributorEmail.value.trim() !== (partner.distributor?.email ?? '')) {
    changes.distributorEmail = distributorEmail.value.trim() || null
  }
  if (affiliateRef.value.trim() !== (partner.affiliateRef ?? '')) {
    changes.affiliateRef = affiliateRef.value.trim() || null
  }
  return changes
}

async function save(): Promise<SalesPartner | null> {
  if (!props.partner) {
    return salesPartnersApi.create({
      slug: slug.value.trim(),
      name: name.value.trim(),
      ...(distributorEmail.value.trim() ? { distributorEmail: distributorEmail.value.trim() } : {}),
      ...(affiliateRef.value.trim() ? { affiliateRef: affiliateRef.value.trim() } : {}),
    })
  }
  const changes = changesTo(props.partner)
  return Object.keys(changes).length > 0 ? salesPartnersApi.update(props.partner.id, changes) : null
}

async function submit() {
  error.value = validationError()
  if (error.value || saving.value) return
  saving.value = true
  try {
    const saved = await save()
    if (saved) {
      success(props.partner ? t('salesPartners.admin.saved') : t('salesPartners.admin.created'))
      emit('saved', saved)
    }
    emit('close')
  } catch (failure) {
    error.value = refusalText(failure)
  } finally {
    saving.value = false
  }
}

/** A pending request keeps the dialog open, so its answer is not lost. */
function close() {
  if (!saving.value) emit('close')
}
</script>
