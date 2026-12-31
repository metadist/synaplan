import { computed, onScopeDispose, ref, watch, type Ref } from 'vue'
import { ApiError } from '@/services/api/httpClient'
import { projectSearchApi, type ProjectSearchAnswer } from '@/services/api/projectSearchApi'
import { isDefaultChatTitle } from '@/stores/chats'
import { useProjectsStore } from '@/stores/projects'

/** A pause in the typing this long starts the search. */
const TYPING_PAUSE_MS = 250

export type ProjectSearchState = 'idle' | 'loading' | 'ready' | 'failed' | 'limited'

const NOTHING: ProjectSearchAnswer = {
  success: true,
  chats: [],
  messages: [],
  next: null,
  items: [],
  files: [],
}

/** What is typed into the search field of a project, and what it finds; the last search wins. */
export function useProjectSearch(projectId: Ref<string>) {
  const projects = useProjectsStore()
  const query = ref('')
  const found = ref<ProjectSearchAnswer>(NOTHING)
  const state = ref<ProjectSearchState>('idle')
  const loadingMore = ref(false)
  /** The next page could not be read; the ones before stay on screen. */
  const moreFailed = ref(false)
  let searches = 0
  let timer: ReturnType<typeof setTimeout> | undefined

  const count = computed(
    () =>
      found.value.chats.length +
      found.value.messages.length +
      found.value.items.length +
      found.value.files.length
  )

  function reset(): void {
    clearTimeout(timer)
    searches++
    found.value = NOTHING
    state.value = 'idle'
    loadingMore.value = false
    moreFailed.value = false
  }

  /** Search now, without waiting for the pause. */
  async function run(): Promise<void> {
    clearTimeout(timer)
    const words = query.value.trim()
    if (words === '') return reset()
    const search = ++searches
    state.value = 'loading'
    loadingMore.value = false
    moreFailed.value = false
    try {
      const answer = await projectSearchApi.search(projectId.value, words)
      if (search !== searches) return
      // A chat without a name of its own is no hit for the word "chat".
      const chats = answer.chats.filter(
        (chat) => !isDefaultChatTitle(chat.title.map((part) => part.text).join(''))
      )
      found.value = { ...answer, chats }
      state.value = 'ready'
    } catch (error) {
      if (!(await projects.stillThere(projectId.value)) || search !== searches) return
      found.value = NOTHING
      state.value = error instanceof ApiError && error.status === 429 ? 'limited' : 'failed'
    }
  }

  async function more(): Promise<void> {
    const offset = found.value.next
    if (offset === null || loadingMore.value || state.value !== 'ready') return
    const search = searches
    loadingMore.value = true
    moreFailed.value = false
    try {
      const page = await projectSearchApi.search(projectId.value, query.value.trim(), offset)
      if (search !== searches) return
      // A message written meanwhile moves the pages by one: none is listed twice.
      const known = new Set(found.value.messages.map((message) => message.id))
      found.value = {
        ...found.value,
        messages: [
          ...found.value.messages,
          ...page.messages.filter((message) => !known.has(message.id)),
        ],
        next: page.next,
      }
    } catch {
      if (search === searches) moreFailed.value = true
    } finally {
      if (search === searches) loadingMore.value = false
    }
  }

  watch(query, (now, before) => {
    if (now.trim() === before.trim()) return
    clearTimeout(timer)
    if (now.trim() === '') return reset()
    // What an earlier search still brings is no answer to the new words.
    searches++
    state.value = 'loading'
    loadingMore.value = false
    timer = setTimeout(() => void run(), TYPING_PAUSE_MS)
  })

  watch(projectId, () => {
    query.value = ''
    reset()
  })

  onScopeDispose(reset)

  return { query, found, state, count, loadingMore, moreFailed, run, more }
}
