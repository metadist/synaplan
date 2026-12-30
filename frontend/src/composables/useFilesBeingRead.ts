import { onUnmounted, watch, type Ref } from 'vue'
import { useFileRefusal } from '@/composables/useFileRefusal'
import type { FileItem } from '@/services/filesService'
import { vectorStateOf } from '@/utils/fileDisplayName'

const FAST_MS = 3000
const SLOW_MS = 10000
const FAST_ROUNDS = 10

/**
 * Keeps a list of files current while the server still reads one of them, and
 * says why when a file it waited for could not be read. `refresh` loads the
 * list again without a spinner.
 */
export function useFilesBeingRead(files: Ref<FileItem[]>, refresh: () => Promise<void>): void {
  const refusal = useFileRefusal()
  let waiting = new Set<number>()
  let timer: ReturnType<typeof setTimeout> | null = null
  let rounds = 0
  let disposed = false

  function stop(): void {
    if (timer) clearTimeout(timer)
    timer = null
  }

  function schedule(): void {
    stop()
    if (disposed || waiting.size === 0) {
      rounds = 0
      return
    }
    timer = setTimeout(() => void ask(), rounds < FAST_ROUNDS ? FAST_MS : SLOW_MS)
    rounds++
  }

  async function ask(): Promise<void> {
    try {
      await refresh()
    } catch (err) {
      console.error('Asking for the files being read failed:', err)
    }
    schedule()
  }

  watch(
    files,
    (list) => {
      refusal.sayUnread(
        list
          .filter((file) => waiting.has(file.id) && vectorStateOf(file) === 'failed')
          .map((file) => ({ filename: file.filename, status: 'error', code: file.failure }))
      )
      waiting = new Set(
        list.filter((file) => vectorStateOf(file) === 'pending').map((file) => file.id)
      )
      schedule()
    },
    { immediate: true }
  )

  onUnmounted(() => {
    disposed = true
    stop()
  })
}
