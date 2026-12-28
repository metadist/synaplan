import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { captureNativePhoto, isNativeCameraAvailable } from '@/services/api/nativeCamera'
import {
  consumePendingShortcut,
  onShortcutAction,
  type ShortcutActionName,
} from '@/services/api/nativeShortcuts'

/** The part of the composer a home-screen shortcut drives. */
export interface ShortcutComposer {
  startDictation: () => Promise<boolean>
  uploadFiles: (files: File[]) => Promise<unknown>
}

type ComposerAction = Exclude<ShortcutActionName, 'open'>

/**
 * Home-screen shortcuts of the native app: dictate, or take a photo for the
 * chat. A shortcut that was already handled (same token) runs only once.
 */
export function useNativeShortcuts(
  composer: Ref<ShortcutComposer | null>,
  guest: { active: () => boolean; gate: (key: string) => void }
) {
  const { t } = useI18n()
  const { error: showErrorToast } = useNotification()
  const handledTokens = new Set<string>()
  let stopListen: (() => void) | null = null

  // The composer is `v-if`-gated behind provider setup, so a shortcut can
  // arrive before it exists. The action is parked here and run by the watcher
  // below once the composer is mounted, instead of polling for the ref:
  // dictation and the camera are useless without an input to hand their
  // result to, and a captured photo with nowhere to go would be silently
  // discarded.
  const queued = ref<ComposerAction | null>(null)

  async function run(input: ShortcutComposer, action: ComposerAction): Promise<void> {
    if ('dictate' === action) {
      await input.startDictation()
      return
    }
    if (guest.active()) {
      guest.gate('attach')
      return
    }
    if (!isNativeCameraAvailable()) {
      showErrorToast(t('chatInput.cameraUnavailable'))
      return
    }
    const file = await captureNativePhoto()
    if (file) {
      await composer.value?.uploadFiles([file])
    }
  }

  function handle(action: ShortcutActionName, token: string): void {
    if (token && handledTokens.has(token)) {
      return
    }
    if (token) {
      handledTokens.add(token)
    }
    if ('open' !== action) {
      queued.value = action
    }
  }

  watch(
    [composer, queued],
    ([input, action]) => {
      if (!input || !action) {
        return
      }
      queued.value = null
      void run(input, action)
    },
    { flush: 'post' }
  )

  onMounted(() => {
    if (!isNativeApp()) {
      return
    }
    stopListen = onShortcutAction((payload) => {
      handle(payload.action, payload.token)
    })
    void consumePendingShortcut().then((pending) => {
      if (pending) {
        handle(pending.action, pending.token)
      }
    })
  })

  onBeforeUnmount(() => {
    stopListen?.()
    stopListen = null
  })
}
