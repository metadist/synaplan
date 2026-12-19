<template>
  <div>
    <form
      class="flex flex-col sm:flex-row sm:items-end gap-3"
      novalidate
      data-testid="form-partner-add-person"
      @submit.prevent="submit"
    >
      <div class="flex-1 min-w-0">
        <label :for="`${uid}-email`" class="block text-sm txt-primary">
          {{ $t('salesPartners.admin.peoplePanel.addEmail') }}
        </label>
        <input
          :id="`${uid}-email`"
          v-model="email"
          type="email"
          maxlength="128"
          autocomplete="off"
          :aria-describedby="`${uid}-hint`"
          :class="fieldClass"
          class="w-full"
          data-testid="input-partner-person-email"
        />
      </div>
      <div>
        <label :for="`${uid}-role`" class="block text-sm txt-primary">
          {{ $t('salesPartners.people.role') }}
        </label>
        <select
          :id="`${uid}-role`"
          v-model="role"
          :class="fieldClass"
          class="w-full sm:w-auto"
          data-testid="select-partner-person-role"
        >
          <option v-for="option in ROLES" :key="option" :value="option">
            {{ $t(`salesPartners.role.${option}`) }}
          </option>
        </select>
      </div>
      <button
        type="submit"
        class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
        :disabled="saving || !email.trim()"
        data-testid="btn-partner-person-add"
      >
        {{ $t('common.add') }}
      </button>
    </form>
    <p :id="`${uid}-hint`" class="text-xs txt-secondary mt-2">
      {{ $t('salesPartners.admin.peoplePanel.addHint') }}
    </p>
    <p
      v-if="error"
      role="alert"
      class="text-sm text-red-600 dark:text-red-400 mt-2"
      data-testid="text-partner-person-error"
    >
      {{ error }}
    </p>
  </div>
</template>

<script setup lang="ts">
import { ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { usePartnerRefusal } from '@/composables/usePartnerRefusal'
import { salesPartnersApi, type PartnerRole } from '@/services/api/salesPartnersApi'

const ROLES: PartnerRole[] = ['customer', 'manager']

/**
 * Adds an account to a partner by its address. An account that has another
 * partner moves here; the server refuses one that signs in through a partner.
 */
const props = defineProps<{ partnerId: number }>()
const emit = defineEmits<{ added: [] }>()

const { t } = useI18n()
const { success } = useNotification()
const refusalText = usePartnerRefusal()
const uid = useId()

const fieldClass =
  'mt-1 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]'

const email = ref('')
const role = ref<PartnerRole>('customer')
const saving = ref(false)
const error = ref('')

watch(
  () => props.partnerId,
  () => {
    email.value = ''
    role.value = 'customer'
    error.value = ''
  }
)

async function submit() {
  const address = email.value.trim()
  if (!address || saving.value) return
  saving.value = true
  error.value = ''
  try {
    await salesPartnersApi.putPerson(props.partnerId, address, role.value)
    success(t('salesPartners.admin.peoplePanel.added', { email: address }))
    email.value = ''
    role.value = 'customer'
    emit('added')
  } catch (failure) {
    error.value = refusalText(failure)
  } finally {
    saving.value = false
  }
}
</script>
