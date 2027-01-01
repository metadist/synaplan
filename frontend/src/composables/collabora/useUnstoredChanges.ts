import { ref } from 'vue'

/**
 * Knows whether something typed is not in the stored file yet, as far as the
 * page can tell. The editor itself calls a document unmodified as soon as it
 * is written out. Whether the server took it is another question, also when
 * the editor saved by itself.
 *
 * Counts how often somebody began to type after the document was written out.
 * The editor uploads one version at a time, and takes the last one it has
 * written when the one before is through. An answer of the server is about the
 * version on its way, not about what was typed or written since.
 */
export function useUnstoredChanges() {
  const isUnstored = ref(false)
  let isModified = false
  let typed = 0
  let written = 0
  let uploading: number | null = null

  /** `Doc_ModifiedStatus` */
  function onModified(modified: boolean): void {
    if (modified) {
      if (!isModified) typed++
      isUnstored.value = true
    } else if (isModified) {
      // The editor can say it twice. The second time nothing is on its way.
      written = typed
      uploading ??= written
    }
    isModified = modified
  }

  /** The server has taken the version on its way. */
  function onStored(): void {
    const stored = uploading ?? written
    uploading = written > stored ? written : null
    isUnstored.value = isModified || stored < typed
  }

  /** Another document, or the same one opened again. */
  function reset(): void {
    isModified = false
    typed = written = 0
    uploading = null
    isUnstored.value = false
  }

  return { isUnstored, onModified, onStored, reset }
}
