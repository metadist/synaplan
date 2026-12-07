import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, reactive } from 'vue'
import { FolderIcon } from '@heroicons/vue/24/outline'
import {
  clearSearchRecents,
  forgetSearchRecent,
  useSearchRecents,
} from '@/composables/search/useSearchRecents'
import type { SearchResult } from '@/composables/search/types'

const auth = reactive<{ user: { id: number } | null; isImpersonating: boolean }>({
  user: { id: 7 },
  isImpersonating: false,
})

vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))

const KEY = 'synaplan.search.recents.7'
const chat: SearchResult = {
  id: 'chat:1',
  kind: 'chat',
  title: 'Plumber invoice',
  route: '/?chat=1',
  icon: FolderIcon,
  matchedBy: 'lexical',
}

describe('useSearchRecents', () => {
  beforeEach(() => {
    localStorage.clear()
    auth.user = { id: 7 }
    auth.isImpersonating = false
  })

  it('stores a recent per user and removes it on logout', () => {
    const scope = effectScope()
    const recents = scope.run(() => useSearchRecents())!
    recents.remember(chat)
    expect(JSON.parse(localStorage.getItem(KEY) ?? '[]')).toHaveLength(1)

    clearSearchRecents(7)
    expect(localStorage.getItem(KEY)).toBeNull()
    scope.stop()
  })

  it('neither shows nor writes recents while an admin impersonates someone', () => {
    localStorage.setItem(KEY, JSON.stringify([{ id: 'chat:9', kind: 'chat', title: 'Private' }]))
    auth.isImpersonating = true
    const scope = effectScope()
    const recents = scope.run(() => useSearchRecents())!

    expect(recents.recents.value).toEqual([])
    recents.remember(chat)
    expect(JSON.parse(localStorage.getItem(KEY) ?? '[]')).toEqual([
      { id: 'chat:9', kind: 'chat', title: 'Private' },
    ])
    scope.stop()
  })

  it('drops a gone item from storage and from an open palette', async () => {
    const scope = effectScope()
    const recents = scope.run(() => useSearchRecents())!
    recents.remember(chat)
    recents.remember({ ...chat, id: 'file:3', kind: 'file', title: 'Invoice.pdf' })

    forgetSearchRecent('chat:1')
    await nextTick()

    expect(recents.recents.value.map((recent) => recent.id)).toEqual(['file:3'])
    expect(JSON.parse(localStorage.getItem(KEY) ?? '[]')).toHaveLength(1)
    scope.stop()
  })

  it('leaves the stored list alone for an id it does not hold or while impersonating', () => {
    const stored = JSON.stringify([{ id: 'chat:1', kind: 'chat', title: 'Plumber invoice' }])
    localStorage.setItem(KEY, stored)

    forgetSearchRecent('chat:2')
    expect(localStorage.getItem(KEY)).toBe(stored)

    auth.isImpersonating = true
    forgetSearchRecent('chat:1')
    expect(localStorage.getItem(KEY)).toBe(stored)
  })

  it('reads the list again when another tab changed it', async () => {
    const scope = effectScope()
    const recents = scope.run(() => useSearchRecents())!
    recents.remember(chat)

    localStorage.setItem(KEY, '[]')
    window.dispatchEvent(new StorageEvent('storage', { key: KEY }))
    await nextTick()

    expect(recents.recents.value).toEqual([])
    scope.stop()
  })
})
