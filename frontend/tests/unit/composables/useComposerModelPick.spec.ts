import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref, type WritableComputedRef } from 'vue'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useComposerModelPick } from '@/composables/useComposerModelPick'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useAuthStore } from '@/stores/auth'
import { useChatModelPickStore } from '@/stores/chatModelPick'
import { useChatsStore, type Chat } from '@/stores/chats'
import { useIncognitoStore } from '@/stores/incognito'
import { useIncomingStore } from '@/stores/incoming'
import { useProjectChatsStore } from '@/stores/projectChats'
import { projectsApi, type ProjectChatItem } from '@/services/api/projectsApi'
import type { IamSharedItem } from '@/services/api/iamApi'
import type { AIModel } from '@/types/ai-models'

const signedIn = vi.hoisted(() => ({ user: null as { value: unknown } | null }))

vi.mock('@/services/authService', async () => {
  const { ref } = await import('vue')
  signedIn.user = ref<unknown>(null)
  return { authService: { getUser: () => signedIn.user, isAuthenticated: () => true } }
})

vi.mock('@/services/api/projectsApi', () => ({ projectsApi: { createChat: vi.fn() } }))

const FAST = 11
const THOROUGH = 22

const model = (id: number) => ({ id, name: `Model ${id}` }) as unknown as AIModel
const chat = (id: number, messageCount = 3) => ({ id, title: '', messageCount }) as unknown as Chat

function offer(...ids: number[]): void {
  useAiConfigStore().models = { CHAT: ids.map(model) }
}

async function open(chatId: number | null): Promise<void> {
  useChatsStore().activeChatId = chatId
  await nextTick()
}

const opening = ref(false)

/** Puts the composer on the page, as when the person comes back to the chat. */
function mountComposer() {
  let pick!: WritableComputedRef<number | null>
  const wrapper = mount(
    defineComponent({
      setup() {
        pick = useComposerModelPick(opening)
        return () => h('div')
      },
    })
  )
  return { pick, wrapper }
}

function signIn(userId: number | null): void {
  useAuthStore().user = (userId === null ? null : { id: userId, email: 'a@example.com' }) as never
}

/** The page as it starts: new stores, the browser's storage as it was left. */
async function load(
  chatId: number | null,
  { userId = 7 as number | null, models = [FAST, THOROUGH] } = {}
): Promise<WritableComputedRef<number | null>> {
  setActivePinia(createPinia())
  signIn(userId)
  offer(...models)
  useChatsStore().chats = [chat(1), chat(2)]
  useChatsStore().activeChatId = chatId

  const { pick } = mountComposer()
  await nextTick()
  return pick
}

describe('useComposerModelPick', () => {
  beforeEach(() => {
    localStorage.clear()
    sessionStorage.clear()
    opening.value = false
  })

  it('brings the pick of a chat back after a reload', async () => {
    const pick = await load(1)
    pick.value = THOROUGH

    expect((await load(1)).value).toBe(THOROUGH)
  })

  it('keeps one pick per chat', async () => {
    const pick = await load(1)
    pick.value = THOROUGH

    await open(2)
    expect(pick.value).toBeNull()
    pick.value = FAST

    await open(1)
    expect(pick.value).toBe(THOROUGH)
    await open(2)
    expect(pick.value).toBe(FAST)
  })

  it('goes back to the default when the person picks the default', async () => {
    const pick = await load(1)
    pick.value = THOROUGH
    pick.value = null

    expect((await load(1)).value).toBeNull()
  })

  it('has the pick before the models are loaded', async () => {
    ;(await load(1)).value = THOROUGH

    const pick = await load(1, { models: [] })
    expect(pick.value).toBe(THOROUGH)

    offer(FAST, THOROUGH)
    await nextTick()
    expect(pick.value).toBe(THOROUGH)
  })

  it('brings the pick back when the sign-in is known only after the page', async () => {
    ;(await load(1)).value = THOROUGH

    const pick = await load(1, { userId: null })
    expect(pick.value).toBeNull()

    signIn(7)
    await nextTick()
    expect(pick.value).toBe(THOROUGH)
  })

  it('forgets a model that is no longer offered', async () => {
    ;(await load(1)).value = THOROUGH

    expect((await load(1, { models: [FAST] })).value).toBeNull()
    expect((await load(1)).value).toBeNull()
  })

  it('drops the model on screen when it is taken away', async () => {
    const pick = await load(1)
    pick.value = THOROUGH

    offer(FAST)
    await nextTick()

    expect(pick.value).toBeNull()
    expect((await load(1)).value).toBeNull()
  })

  it('carries a pick from the blank page into the chat it starts', async () => {
    const pick = await load(null)
    pick.value = THOROUGH

    useChatsStore().chats = [chat(3, 0), chat(1)]
    await open(3)

    expect(pick.value).toBe(THOROUGH)
    expect((await load(3)).value).toBe(THOROUGH)
  })

  it('does not carry a pick from the blank page into an older chat', async () => {
    const pick = await load(null)
    pick.value = THOROUGH

    await open(1)

    expect(pick.value).toBeNull()
  })

  it('gives a pick made while New chat opens to the new chat', async () => {
    const pick = await load(1)
    pick.value = FAST

    opening.value = true
    await nextTick()
    expect(pick.value).toBeNull()
    pick.value = THOROUGH

    useChatsStore().chats = [chat(3, 0), chat(1)]
    await open(3)
    opening.value = false
    await nextTick()

    expect(pick.value).toBe(THOROUGH)
    await open(1)
    expect(pick.value).toBe(FAST)
  })

  it('does not show the picks of another account', async () => {
    ;(await load(1)).value = THOROUGH

    expect((await load(1, { userId: 8 })).value).toBeNull()
  })

  it('remembers nothing for a guest', async () => {
    const pick = await load(1, { userId: null })
    pick.value = THOROUGH

    expect(pick.value).toBe(THOROUGH)
    expect(localStorage.length).toBe(0)
  })

  it('holds a pick in an incognito session only until it ends', async () => {
    const pick = await load(1)
    pick.value = FAST
    useIncognitoStore().active = true
    await nextTick()
    pick.value = THOROUGH

    useIncognitoStore().active = false
    await nextTick()

    expect(pick.value).toBe(FAST)
    expect((await load(1)).value).toBe(FAST)
  })

  it('goes on in an incognito session with what was just picked, not with what is remembered', async () => {
    const pick = await load(1)
    pick.value = FAST
    useIncognitoStore().active = true
    await nextTick()
    expect(pick.value).toBe(FAST)

    // The reload brings the chat first and then the session on top of it.
    const reloaded = await load(1)
    expect(reloaded.value).toBe(FAST)
    useIncognitoStore().active = true
    await nextTick()
    expect(reloaded.value).toBeNull()
  })

  describe('in a project chat', () => {
    const intoProject = (chatId: number) =>
      useProjectChatsStore().set('p1', [{ id: chatId } as unknown as ProjectChatItem])

    it('holds a pick only until the person leaves the chat', async () => {
      const pick = await load(1)
      intoProject(1)
      pick.value = THOROUGH
      expect(pick.value).toBe(THOROUGH)
      expect(useChatModelPickStore().remembered(1)).toBeNull()

      await open(2)
      await open(1)

      expect(pick.value).toBeNull()
    })

    it('holds it no longer in a chat of a project somebody else shares', async () => {
      const pick = await load(9)
      useIncomingStore().chats = [{ id: '9' } as unknown as IamSharedItem]
      pick.value = THOROUGH
      expect(pick.value).toBe(THOROUGH)
      expect(useChatModelPickStore().remembered(9)).toBeNull()
    })

    it('does not bring back a pick made before the chat was moved into it', async () => {
      const pick = await load(1)
      pick.value = THOROUGH
      await open(2)
      intoProject(1)

      await open(1)

      expect(pick.value).toBeNull()
      expect(useChatModelPickStore().remembered(1)).toBeNull()
    })

    it('gives a pick made while New chat opens to the new chat', async () => {
      const pick = await load(1)
      opening.value = true
      await nextTick()
      pick.value = THOROUGH

      vi.mocked(projectsApi.createChat).mockResolvedValue({ id: 9 } as unknown as ProjectChatItem)
      await useProjectChatsStore().create('p1')
      await open(9)
      opening.value = false
      await nextTick()

      expect(pick.value).toBe(THOROUGH)
      expect(useChatModelPickStore().remembered(9)).toBeNull()
    })

    it('holds a pick while the person looks at another page', async () => {
      await load(1)
      intoProject(1)
      const { pick, wrapper } = mountComposer()
      pick.value = THOROUGH
      wrapper.unmount()

      expect(mountComposer().pick.value).toBe(THOROUGH)
    })

    it('forgets a pick made before the projects were loaded', async () => {
      const pick = await load(1)
      pick.value = THOROUGH
      intoProject(1)
      await nextTick()

      expect(pick.value).toBe(THOROUGH)
      expect((await load(1)).value).toBeNull()
    })
  })

  it('forgets every pick when all are cleared', async () => {
    const pick = await load(1)
    pick.value = THOROUGH
    await open(2)
    pick.value = FAST

    useChatModelPickStore().clear()

    expect(pick.value).toBeNull()
    await open(1)
    expect(pick.value).toBeNull()
  })
})
