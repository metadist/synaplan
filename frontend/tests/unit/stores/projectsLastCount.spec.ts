import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import { useProjectsStore } from '@/stores/projects'
import {
  keepProjectCount,
  lastProjectCount,
  useProjectsLastCountStore,
} from '@/stores/projectsLastCount'
import { projectItem } from '../projects/fixtures'

const KEY = 'projects-last-count'

describe('the project count a device remembers', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  it('gives the count back to the account it was kept for', () => {
    keepProjectCount(7, 4)

    expect(lastProjectCount(7)).toBe(4)
  })

  it('knows nothing for another account, a guest, or a device that never looked', () => {
    expect(lastProjectCount(7)).toBeNull()

    keepProjectCount(7, 4)
    expect(lastProjectCount(8)).toBeNull()
    expect(lastProjectCount(null)).toBeNull()
  })

  it('remembers that an account had no project yet', () => {
    keepProjectCount(7, 0)

    expect(lastProjectCount(7)).toBe(0)
  })

  it('keeps a number and the account id, never a name', () => {
    keepProjectCount(7, 2)

    expect(JSON.parse(localStorage.getItem(KEY) as string)).toEqual({ user: 7, count: 2 })
  })

  it('forgets when the account has no projects here, and for a guest', () => {
    keepProjectCount(7, 4)
    keepProjectCount(7, null)
    expect(localStorage.getItem(KEY)).toBeNull()

    keepProjectCount(7, 4)
    keepProjectCount(null, 4)
    expect(localStorage.getItem(KEY)).toBeNull()
  })

  it.each(['not json', '5', '[]', '{"user":7}', '{"user":7,"count":"4"}', '{"user":7,"count":-1}'])(
    'reads %s as nothing kept',
    (stored) => {
      localStorage.setItem(KEY, stored)

      expect(lastProjectCount(7)).toBeNull()
    }
  )

  it('works without storage: nothing is kept and nothing throws', () => {
    const blocked = (): never => {
      throw new Error('blocked')
    }

    vi.spyOn(localStorage, 'setItem').mockImplementationOnce(blocked)
    expect(() => keepProjectCount(7, 4)).not.toThrow()

    vi.spyOn(localStorage, 'removeItem').mockImplementationOnce(blocked)
    expect(() => keepProjectCount(7, null)).not.toThrow()

    vi.spyOn(localStorage, 'getItem').mockImplementationOnce(blocked)
    expect(lastProjectCount(7)).toBeNull()
  })
})

describe('the place of the project list before it has answered', () => {
  const person = { id: 7, email: 'person@example.com', level: 'CORE' }
  const other = { id: 8, email: 'other@example.com', level: 'CORE' }

  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
  })

  /** The list as the account sees it once it has answered. */
  async function answered(count: number, available = true) {
    const list = useProjectsStore()
    list.projects = Array.from({ length: count }, (_, at) => projectItem({ id: `p${at}` }))
    list.available = available
    list.loaded = true
    await nextTick()
    return list
  }

  it('holds nothing for an account this device has not seen with projects', () => {
    useAuthStore().user = person

    expect(useProjectsLastCountStore().expected).toBeNull()
  })

  it('holds nothing once the list has answered, and the rows of that answer after a sign-out and back', async () => {
    useAuthStore().user = person
    const held = useProjectsLastCountStore()
    const list = await answered(2)
    expect(held.expected).toBeNull()

    list.reset()
    expect(held.expected).toBe(2)
  })

  it('follows the list: a project made or deleted changes what is held next time', async () => {
    useAuthStore().user = person
    const held = useProjectsLastCountStore()
    const list = await answered(2)

    list.projects = list.projects.slice(1)
    await nextTick()
    list.reset()
    expect(held.expected).toBe(1)
  })

  it('takes the answer that was there before anybody asked for the place', async () => {
    useAuthStore().user = person
    const list = await answered(3)

    const held = useProjectsLastCountStore()
    list.reset()
    expect(held.expected).toBe(3)
  })

  it('holds no row of the account before for the next one', async () => {
    const auth = useAuthStore()
    auth.user = person
    const held = useProjectsLastCountStore()
    const list = await answered(4)
    list.reset()

    auth.user = other
    expect(held.expected).toBeNull()

    auth.user = null
    expect(held.expected).toBeNull()

    auth.user = person
    expect(held.expected).toBe(4)
  })

  it('forgets an account whose projects are off now', async () => {
    useAuthStore().user = person
    const held = useProjectsLastCountStore()
    let list = await answered(4)
    list.reset()
    expect(held.expected).toBe(4)

    list = await answered(0, false)
    list.reset()
    expect(held.expected).toBeNull()
  })

  it('keeps what it knew while the list could not be read', async () => {
    useAuthStore().user = person
    const held = useProjectsLastCountStore()
    const list = await answered(2)
    list.reset()

    list.loadFailed = true
    await nextTick()
    expect(held.expected).toBe(2)
  })
})
