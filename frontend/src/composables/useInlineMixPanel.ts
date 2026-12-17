import { computed, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'
import { useModelMixStore } from '@/stores/modelMix'

/**
 * Speed config (model mixes) on the empty chat. The expanded card would show
 * on a fresh, non-incognito chat until the user interacts anywhere (tap,
 * click or typing); it then collapses into the round ModelMixControl button.
 * The store flag keeps that button hidden while the card is up. The card is
 * switched off for now, so `visible` stays false.
 */
export function useInlineMixPanel(activeChatId: Ref<number | null | undefined>) {
  const modelMixStore = useModelMixStore()
  const dismissed = ref(false)
  const panelEl = ref<HTMLElement | null>(null)

  const visible = computed(() => false)

  watch(visible, (on) => {
    modelMixStore.inlinePanelVisible = on
  })

  const dismiss = () => {
    dismissed.value = true
  }

  // A fresh chat gets the card back.
  watch(activeChatId, () => {
    dismissed.value = false
  })

  // Any pointer press outside the card and any keystroke (the composer is
  // focused on load, so typing lands there) collapse it.
  const onPointer = (event: PointerEvent) => {
    if (!visible.value) return
    if (panelEl.value?.contains(event.target as Node)) return
    dismiss()
  }

  const onKeydown = () => {
    if (!visible.value) return
    dismiss()
  }

  onMounted(() => {
    modelMixStore.inlinePanelVisible = visible.value
    document.addEventListener('pointerdown', onPointer)
    document.addEventListener('keydown', onKeydown)
  })

  onBeforeUnmount(() => {
    modelMixStore.inlinePanelVisible = false
    document.removeEventListener('pointerdown', onPointer)
    document.removeEventListener('keydown', onKeydown)
  })

  return { visible, panelEl, dismiss }
}
