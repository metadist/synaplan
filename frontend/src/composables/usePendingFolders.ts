import { ref, watch, type Ref } from 'vue'
import { draftAccount } from '@/services/draftStorage'
import { loadPendingFolders, savePendingFolders } from '@/utils/pendingFolders'

/** The empty folders of the account that is signed in, see `utils/pendingFolders.ts`. */
export function usePendingFolders(): {
  pendingFolders: Readonly<Ref<readonly string[]>>
  setPendingFolders: (folders: string[]) => void
} {
  let owner = draftAccount.value
  const pendingFolders = ref<string[]>(loadPendingFolders(owner))

  // A session that ends keeps the page as it is until somebody signs in.
  watch(
    draftAccount,
    (now) => {
      if (now === null || now === owner) return
      owner = now
      pendingFolders.value = loadPendingFolders(owner)
    },
    { flush: 'sync' }
  )

  function setPendingFolders(folders: string[]): void {
    pendingFolders.value = folders
    savePendingFolders(owner, folders)
  }

  return { pendingFolders, setPendingFolders }
}
