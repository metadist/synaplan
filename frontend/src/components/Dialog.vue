<template>
  <Teleport :to="teleportTarget">
    <Transition name="dialog-fade">
      <div
        v-if="dialog.isOpen"
        class="modal-overlay fixed inset-0 z-[10000] flex items-center justify-center p-4"
        data-testid="modal-dialog-root"
        @click.self="handleBackdropClick"
      >
        <!-- Backdrop -->
        <div
          class="absolute inset-0 bg-black/50 dark:bg-black/70 backdrop-blur-sm"
          data-testid="modal-dialog-backdrop"
        ></div>

        <!-- Dialog -->
        <div
          ref="panelRef"
          class="modal-panel relative surface-card rounded-xl shadow-2xl max-w-md w-full p-6 space-y-4 overflow-y-auto scroll-thin animate-scale-in focus:outline-none"
          role="dialog"
          aria-modal="true"
          aria-labelledby="modal-dialog-title"
          aria-describedby="modal-dialog-message"
          tabindex="-1"
          data-testid="modal-dialog"
        >
          <!-- Icon based on type/danger -->
          <div class="flex items-center gap-3">
            <div
              :class="[
                'flex-shrink-0 w-10 h-10 rounded-full flex items-center justify-center',
                dialog.danger
                  ? 'bg-red-500/10 text-red-500'
                  : 'bg-[var(--brand)]/10 text-[var(--brand)]',
              ]"
            >
              <ExclamationTriangleIcon v-if="dialog.danger" class="w-6 h-6" />
              <QuestionMarkCircleIcon
                v-else-if="dialog.type === 'confirm' || dialog.type === 'choice'"
                class="w-6 h-6"
              />
              <InformationCircleIcon v-else class="w-6 h-6" />
            </div>

            <!-- Title -->
            <h3
              id="modal-dialog-title"
              class="min-w-0 break-words text-lg font-semibold txt-primary"
            >
              {{ dialog.title }}
            </h3>
          </div>

          <!-- Message -->
          <p id="modal-dialog-message" class="break-words txt-secondary text-sm leading-relaxed">
            {{ dialog.message }}
          </p>

          <!-- Input for prompt -->
          <textarea
            v-if="dialog.type === 'prompt' && dialog.multiline"
            ref="inputRef"
            v-model="inputValue"
            rows="5"
            :placeholder="dialog.placeholder"
            class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm pointer-coarse:text-base/5 focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="input-dialog-prompt"
            @keydown.esc="handleCancel"
          />
          <input
            v-else-if="dialog.type === 'prompt'"
            ref="inputRef"
            v-model="inputValue"
            type="text"
            :placeholder="dialog.placeholder"
            class="w-full px-4 py-2.5 rounded-xl border border-light-border/30 dark:border-dark-border/20 surface-card txt-primary text-sm pointer-coarse:text-base/5 focus:outline-none focus:ring-2 focus:ring-[var(--brand)] transition-all"
            data-testid="input-dialog-prompt"
            @keydown.enter.prevent="handleConfirm"
            @keydown.esc="handleCancel"
          />

          <DialogAcknowledge
            v-if="dialog.acknowledge"
            v-model="dialog.acknowledged"
            :label="dialog.acknowledge"
            :notice="dialog.notice"
          />

          <!-- Actions. A tap here must not reach the global tap-to-dismiss
               (services/keyboardDismiss.ts): it blurs the field on pointerup, the
               closing keyboard moves the dialog, and Safari on an iPhone drops a
               click whose target has moved. The click closes the dialog and, with
               it, the keyboard. -->
          <div class="flex gap-3 justify-end pt-2" @pointerup.stop>
            <button
              v-if="dialog.type !== 'alert'"
              class="px-4 py-2 rounded-xl border border-light-border/30 dark:border-dark-border/20 txt-secondary hover:bg-black/5 dark:hover:bg-white/5 transition-all text-sm font-medium"
              data-testid="btn-dialog-cancel"
              @click="handleCancel"
            >
              {{ dialog.cancelText }}
            </button>
            <button
              v-if="dialog.extraText"
              class="btn-danger px-4 py-2 rounded-xl text-sm font-medium"
              data-testid="btn-dialog-extra"
              @click="handleExtra"
            >
              {{ dialog.extraText }}
            </button>
            <button
              :class="[
                'px-4 py-2 rounded-xl text-sm font-medium transition-all disabled:opacity-50 disabled:cursor-not-allowed',
                dialog.danger ? 'bg-red-500 hover:bg-red-600 text-white' : 'btn-primary',
              ]"
              :disabled="awaitingAcknowledge()"
              data-testid="btn-dialog-confirm"
              @click="handleConfirm"
            >
              {{ dialog.confirmText }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup lang="ts">
import { ref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { useDialog } from '@/composables/useDialog'
import { useFullscreenTeleportTarget } from '@/composables/useFullscreenTeleportTarget'
import { useKeyboardScrollUndo } from '@/composables/useKeyboardScrollUndo'
import DialogAcknowledge from '@/components/DialogAcknowledge.vue'
import {
  ExclamationTriangleIcon,
  QuestionMarkCircleIcon,
  InformationCircleIcon,
} from '@heroicons/vue/24/outline'

const { dialog, close } = useDialog()
const { teleportTarget } = useFullscreenTeleportTarget()
useKeyboardScrollUndo(() => dialog.value.isOpen)
const inputValue = ref('')
const inputRef = ref<HTMLInputElement | HTMLTextAreaElement>()
const panelRef = ref<HTMLElement>()
let previouslyFocused: HTMLElement | null = null
let restoreFocusTimer: ReturnType<typeof setTimeout> | null = null

const FOCUSABLE =
  'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'

function focusableInPanel(): HTMLElement[] {
  if (!panelRef.value) return []
  return Array.from(panelRef.value.querySelectorAll<HTMLElement>(FOCUSABLE)).filter(
    (el) => !el.hasAttribute('disabled') && el.tabIndex !== -1
  )
}

// Reset input value when dialog opens; trap focus inside the panel.
function clearRestoreFocus(): void {
  if (restoreFocusTimer !== null) {
    clearTimeout(restoreFocusTimer)
    restoreFocusTimer = null
  }
}

watch(
  () => dialog.value.isOpen,
  async (isOpen) => {
    if (isOpen) {
      clearRestoreFocus()
      previouslyFocused =
        document.activeElement instanceof HTMLElement ? document.activeElement : null
      inputValue.value = dialog.value.defaultValue || ''
      await nextTick()
      if (dialog.value.type === 'prompt') {
        inputRef.value?.focus()
      } else if (dialog.value.type === 'confirm' || dialog.value.type === 'choice') {
        // Start on the panel, not Cancel: Enter confirms until a button has focus.
        panelRef.value?.focus()
      } else {
        focusableInPanel()[0]?.focus()
      }
      return
    }
    // Restoring focus inside this keydown re-activates the button that
    // opened the prompt (Enter is still down), so the same dialog opens
    // again (#2056). Move focus after the key event has finished.
    const restore = previouslyFocused
    previouslyFocused = null
    clearRestoreFocus()
    restoreFocusTimer = setTimeout(() => {
      restoreFocusTimer = null
      restore?.focus()
    }, 0)
  }
)

const awaitingAcknowledge = () => Boolean(dialog.value.acknowledge && !dialog.value.acknowledged)

const handleConfirm = () => {
  if (!dialog.value.isOpen || awaitingAcknowledge()) return
  const resolve = dialog.value.resolve
  if (resolve) {
    if (dialog.value.type === 'choice') {
      ;(resolve as (value: 'confirm' | 'extra' | null) => void)('confirm')
    } else if (dialog.value.type === 'confirm') {
      ;(resolve as (value: boolean) => void)(true)
    } else if (dialog.value.type === 'prompt') {
      // OK resolves the raw input — even empty. Cancel/Escape/backdrop resolve
      // null via close(), so callers can tell "confirmed without a note"
      // (reject with no reason) apart from "dismissed".
      ;(resolve as (value: string | null) => void)(inputValue.value)
    } else {
      ;(resolve as () => void)()
    }
  }
  dialog.value.isOpen = false
}

const handleExtra = () => {
  const resolve = dialog.value.resolve
  if (resolve && dialog.value.type === 'choice') {
    ;(resolve as (value: 'confirm' | 'extra' | null) => void)('extra')
  }
  dialog.value.isOpen = false
}

const handleCancel = () => {
  close()
}

const handleBackdropClick = () => {
  if (dialog.value.type !== 'alert') {
    handleCancel()
  }
}

const handleGlobalKeydown = (event: KeyboardEvent) => {
  if (!dialog.value.isOpen) return

  if (event.key === 'Tab') {
    const nodes = focusableInPanel()
    if (nodes.length === 0) {
      event.preventDefault()
      return
    }
    const first = nodes[0]
    const last = nodes[nodes.length - 1]
    const active = document.activeElement
    // Confirm dialogs start on the panel itself; Shift+Tab must not leave it.
    const outside = !nodes.includes(active as HTMLElement)
    if (event.shiftKey && (active === first || outside)) {
      event.preventDefault()
      last.focus()
    } else if (!event.shiftKey && (active === last || outside)) {
      event.preventDefault()
      first.focus()
    }
    return
  }

  if (
    event.key === 'Enter' &&
    (dialog.value.type === 'confirm' || dialog.value.type === 'choice')
  ) {
    // A held Enter that opened the dialog must not confirm it too; an
    // auto-repeat press is never a deliberate answer.
    if (event.repeat) {
      event.preventDefault()
      return
    }
    // A focused dialog button (Cancel, the extra choice) clicks itself on Enter.
    if (focusableInPanel().includes(event.target as HTMLElement)) return
    event.preventDefault()
    handleConfirm()
  }

  if (event.key === 'Escape' && dialog.value.type !== 'alert') {
    event.preventDefault()
    handleCancel()
  }
}

onMounted(() => {
  document.addEventListener('keydown', handleGlobalKeydown)
})

onBeforeUnmount(() => {
  clearRestoreFocus()
  document.removeEventListener('keydown', handleGlobalKeydown)
})
</script>

<style scoped>
.dialog-fade-enter-active,
.dialog-fade-leave-active {
  transition: opacity 0.2s ease;
}

.dialog-fade-enter-from,
.dialog-fade-leave-to {
  opacity: 0;
}

.animate-scale-in {
  animation: scale-in 0.2s ease-out;
}

@keyframes scale-in {
  from {
    opacity: 0;
    transform: scale(0.95);
  }
  to {
    opacity: 1;
    transform: scale(1);
  }
}
</style>
