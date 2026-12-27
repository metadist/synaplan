<template>
  <button
    type="button"
    class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2"
    :disabled="resetting"
    data-testid="btn-reset-defaults"
    @click="confirmReset"
  >
    <ArrowPathIcon :class="['w-4 h-4', resetting && 'animate-spin']" aria-hidden="true" />
    {{ label }}
  </button>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { ArrowPathIcon } from '@heroicons/vue/24/outline'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { resetDefaultModels, type DefaultsPlan } from '@/services/api/configApi'

/**
 * Takes the person back to the default models they started on. An account
 * whose plan has default models of its own goes back to those; every other
 * account gets the suggested models.
 */
const props = defineProps<{
  /** The plan of the account when it starts on default models of its own, else null. */
  plan: DefaultsPlan | null
}>()

const emit = defineEmits<{
  /** The defaults changed on the server: the page reads them again. */
  reset: []
}>()

const { t } = useI18n()
const { confirm } = useDialog()
const { success, error: showError, warning } = useNotification()

const resetting = ref(false)

const label = computed(() =>
  props.plan
    ? t('config.aiModels.resetToPlan', { plan: props.plan.name })
    : t('config.aiModels.resetDefaults')
)

const confirmReset = async () => {
  const plan = props.plan
  const confirmed = await confirm({
    title: label.value,
    message: plan
      ? t('config.aiModels.resetToPlanConfirm', { plan: plan.name })
      : t('config.aiModels.resetDefaultsConfirm'),
    confirmText: label.value,
    cancelText: t('common.cancel'),
  })
  if (!confirmed) return

  resetting.value = true
  try {
    const response = await resetDefaultModels()
    if (!response.success) return
    // The server says which defaults it went back to. The plan of the account
    // may have changed since this page read it.
    const answered = response.plan ?? null
    if (answered) {
      success(t('config.aiModels.resetToPlanSuccess', { plan: answered.name }))
    } else if (Object.keys(response.defaults).length === 0) {
      // The backend skips a suggested model whose provider has no key, so on an
      // install without credentials it applies nothing. Saying "applied" then
      // would be wrong.
      warning(t('config.aiModels.resetDefaultsNoneApplied'))
    } else {
      success(t('config.aiModels.resetDefaultsSuccess'))
    }
    emit('reset')
  } catch {
    showError(
      plan ? t('config.aiModels.resetToPlanError') : t('config.aiModels.resetDefaultsError')
    )
  } finally {
    resetting.value = false
  }
}
</script>
