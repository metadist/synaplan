import { onUnmounted, ref } from 'vue'

/**
 * Copies text to the clipboard and remembers which entry was copied for a
 * moment, so its button can say "Copied".
 */
export function useCopyText(resetAfterMs = 2000) {
  const copiedId = ref<string | null>(null)
  let timer: ReturnType<typeof setTimeout> | null = null

  const copy = async (id: string, text: string): Promise<boolean> => {
    try {
      await navigator.clipboard.writeText(text)
    } catch {
      return false
    }
    copiedId.value = id
    if (timer !== null) clearTimeout(timer)
    timer = setTimeout(() => {
      copiedId.value = null
      timer = null
    }, resetAfterMs)
    return true
  }

  onUnmounted(() => {
    if (timer !== null) clearTimeout(timer)
  })

  return { copiedId, copy }
}
