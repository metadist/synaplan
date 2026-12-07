import { watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { parsePositiveQueryId } from '@/composables/useScrollToMessage'

/**
 * `/files?file=<id>` opens that file: "View file" on /files/search (#1268)
 * and Smart Search file hits. Files stays mounted when only the query
 * changes, so a link opened while Files is on screen arrives through the
 * watcher; the view calls the returned function once its first load is done.
 * The parameter is dropped afterwards so a refresh or Back does not reopen.
 */
export function useFileQueryLink(open: (fileId: number) => void): () => void {
  const route = useRoute()
  const router = useRouter()

  const openFromQuery = (): void => {
    const fileId = parsePositiveQueryId(route.query.file)
    if (fileId === null) return
    open(fileId)
    void router.replace({ path: route.path, query: { ...route.query, file: undefined } })
  }

  watch(() => route.query.file, openFromQuery)

  return openFromQuery
}
