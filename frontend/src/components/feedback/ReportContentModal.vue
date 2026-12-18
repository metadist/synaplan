<script setup lang="ts">
import { computed, ref, toRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { useModalFocus } from '@/composables/useModalFocus'
import type { ReportKind, ReportReason } from '@/services/api/moderationApi'

interface Props {
  isOpen: boolean
  isSubmitting?: boolean
  /**
   * ai_output: an AI answer in the person's own chat; the report is feedback.
   * shared_content: something another person shared; the report asks for review.
   */
  kind?: ReportKind
  /** Visitors without an account may leave an address for the decision. */
  askEmail?: boolean
}

const props = withDefaults(defineProps<Props>(), {
  isSubmitting: false,
  kind: 'ai_output',
  askEmail: false,
})

const emit = defineEmits<{
  close: []
  submit: [data: { reason: ReportReason; details: string; email: string }]
}>()

const { t } = useI18n()

// CSAE stays a first-class choice in both lists: Apple (Guideline 1.2) and
// Google Play require a direct path for the most severe category.
const AI_REASONS: ReportReason[] = [
  'inaccurate',
  'harmful_advice',
  'hate_speech',
  'violence',
  'sexual_content',
  'csae',
  'other',
]
const SHARED_REASONS: ReportReason[] = [
  'harassment',
  'hate_speech',
  'violence',
  'sexual_content',
  'csae',
  'spam',
  'illegal',
  'other',
]

const DETAILS_MAX = 1000
const EMAIL_MAX = 255

const selectedReason = ref<ReportReason | null>(null)
const details = ref('')
const email = ref('')

const reasons = computed(() => (props.kind === 'ai_output' ? AI_REASONS : SHARED_REASONS))
const copy = computed(() => (props.kind === 'ai_output' ? 'ai' : 'shared'))
const emailInvalid = computed(() => {
  const value = email.value.trim()
  return value !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)
})
const canSubmit = computed(
  () => selectedReason.value !== null && !emailInvalid.value && !props.isSubmitting
)

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      selectedReason.value = null
      details.value = ''
      email.value = ''
    }
  }
)

const panel = ref<HTMLElement | null>(null)

// Escape closes like the X; a report already on its way is left to finish.
useModalFocus(panel, toRef(props, 'isOpen'), () => {
  if (!props.isSubmitting) {
    emit('close')
  }
})

const handleSubmit = () => {
  if (!canSubmit.value || selectedReason.value === null) {
    return
  }
  emit('submit', {
    reason: selectedReason.value,
    details: details.value.trim(),
    email: props.askEmail ? email.value.trim() : '',
  })
}
</script>

<template>
  <Teleport to="#app">
    <Transition name="fade">
      <div
        v-if="isOpen"
        class="modal-overlay fixed inset-0 bg-black/50 z-[10000] flex items-center justify-center p-2 sm:p-4"
        data-testid="modal-report-content"
        @click.self="emit('close')"
      >
        <div
          ref="panel"
          class="modal-panel surface-card rounded-2xl shadow-2xl max-w-lg w-full overflow-y-auto scroll-thin"
          role="dialog"
          aria-modal="true"
          aria-labelledby="report-content-title"
          @click.stop
        >
          <div
            class="flex items-center justify-between p-4 sm:p-6 border-b border-light-border/10 dark:border-dark-border/10"
          >
            <div class="flex items-center gap-3">
              <div
                class="w-10 h-10 rounded-xl bg-[var(--status-error-muted)] flex items-center justify-center shrink-0"
              >
                <Icon icon="heroicons:flag" class="w-5 h-5 text-[var(--status-error)]" />
              </div>
              <div>
                <h3
                  id="report-content-title"
                  class="text-base sm:text-lg font-semibold txt-primary"
                >
                  {{ t(`moderation.report.${copy}.title`) }}
                </h3>
                <p class="text-xs txt-secondary">
                  {{ t(`moderation.report.${copy}.subtitle`) }}
                </p>
              </div>
            </div>
            <button
              type="button"
              class="icon-ghost p-2 rounded-xl shrink-0"
              :aria-label="t('common.cancel')"
              @click="emit('close')"
            >
              <Icon icon="heroicons:x-mark" class="w-5 h-5" />
            </button>
          </div>

          <form class="p-4 sm:p-6 space-y-4" @submit.prevent="handleSubmit">
            <fieldset class="space-y-1.5">
              <legend class="text-sm txt-secondary mb-2">
                {{ t('moderation.report.reasonLabel') }}
              </legend>
              <label
                v-for="reason in reasons"
                :key="reason"
                class="flex items-start gap-2.5 p-2.5 rounded-lg cursor-pointer transition-all"
                :class="
                  selectedReason === reason
                    ? 'bg-[var(--status-error-muted)] ring-1 ring-[var(--status-error)]'
                    : 'hover:bg-black/[0.02] dark:hover:bg-white/[0.02]'
                "
                :data-testid="`report-reason-${reason}`"
              >
                <input
                  type="radio"
                  name="report-reason"
                  :value="reason"
                  :checked="selectedReason === reason"
                  class="mt-0.5 accent-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]"
                  @change="selectedReason = reason"
                />
                <span class="flex-1 min-w-0">
                  <span class="block text-sm font-medium txt-primary">
                    {{ t(`moderation.reasons.${reason}.label`) }}
                  </span>
                  <span class="block text-xs txt-secondary leading-relaxed">
                    {{ t(`moderation.reasons.${reason}.hint`) }}
                  </span>
                </span>
              </label>
            </fieldset>

            <div>
              <label for="report-details" class="text-xs font-medium txt-secondary mb-1 block">
                {{ t('moderation.report.detailsLabel') }}
              </label>
              <textarea
                id="report-details"
                v-model="details"
                rows="3"
                :maxlength="DETAILS_MAX"
                class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm resize-none focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
                :placeholder="t('moderation.report.detailsPlaceholder')"
                data-testid="input-report-details"
              />
            </div>

            <div v-if="askEmail">
              <label for="report-email" class="text-xs font-medium txt-secondary mb-1 block">
                {{ t('moderation.report.emailLabel') }}
              </label>
              <input
                id="report-email"
                v-model="email"
                type="email"
                autocomplete="email"
                :maxlength="EMAIL_MAX"
                class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
                :aria-invalid="emailInvalid"
                aria-describedby="report-email-hint"
                data-testid="input-report-email"
              />
              <p v-if="emailInvalid" class="mt-1 text-sm text-red-600 dark:text-red-400">
                {{ t('moderation.report.emailInvalid') }}
              </p>
              <p id="report-email-hint" class="mt-1 text-xs txt-secondary">
                {{ t('moderation.report.emailHint') }}
              </p>
            </div>

            <div class="rounded-xl p-3.5 flex items-start gap-3 surface-chip">
              <Icon
                icon="heroicons:shield-exclamation"
                class="w-5 h-5 shrink-0 mt-0.5 txt-secondary"
              />
              <p class="text-xs txt-secondary leading-relaxed">
                {{ t(`moderation.report.${copy}.explanation`) }}
              </p>
            </div>

            <div class="flex justify-end gap-2 pt-2">
              <button
                type="button"
                class="btn-secondary px-4 py-2.5 text-sm font-medium"
                @click="emit('close')"
              >
                {{ t('common.cancel') }}
              </button>
              <button
                type="submit"
                class="btn-danger px-4 py-2.5 rounded-xl text-sm font-medium flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
                :disabled="!canSubmit"
                data-testid="btn-report-submit"
              >
                <Icon
                  :icon="isSubmitting ? 'mdi:loading' : 'heroicons:flag'"
                  :class="['w-4 h-4', isSubmitting ? 'animate-spin' : '']"
                />
                {{ t('moderation.report.submit') }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
