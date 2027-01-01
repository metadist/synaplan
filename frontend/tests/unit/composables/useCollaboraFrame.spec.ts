import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref, shallowRef, type EffectScope } from 'vue'
import { useCollaboraFrame, type CollaboraAccess } from '@/composables/useCollaboraFrame'

const ORIGIN = 'https://office.example.test'
const HOUR = 60 * 60 * 1000

describe('useCollaboraFrame', () => {
  const editor = { postMessage: vi.fn() }
  const onClose = vi.fn()
  const renew = vi.fn<() => Promise<CollaboraAccess>>()
  let scope: EffectScope
  let collabora: ReturnType<typeof useCollaboraFrame>

  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
    scope = effectScope()
    collabora = scope.run(() =>
      useCollaboraFrame({
        frame: shallowRef({ contentWindow: editor } as unknown as HTMLIFrameElement),
        origin: ref(ORIGIN),
        renew,
        onClose,
      })
    )!
  })

  afterEach(() => {
    scope.stop()
    vi.useRealTimers()
  })

  const says = (
    id: string,
    values: Record<string, unknown> = {},
    from: { origin?: string; source?: unknown } = {}
  ): void => {
    const event = new MessageEvent('message', {
      data: JSON.stringify({ MessageId: id, Values: values }),
      origin: from.origin ?? ORIGIN,
    })
    Object.defineProperty(event, 'source', { value: from.source ?? editor })
    window.dispatchEvent(event)
  }

  const heard = (): Array<{ id: string; values: Record<string, unknown>; origin: string }> =>
    editor.postMessage.mock.calls.map(([data, origin]) => {
      const message = JSON.parse(data as string)
      return { id: message.MessageId, values: message.Values, origin: origin as string }
    })

  const openChanged = (): void => {
    says('App_LoadingStatus', { Status: 'Document_Loaded' })
    says('Doc_ModifiedStatus', { Modified: true })
  }

  it('tells the editor that the page listens, and is ready once the document is loaded', () => {
    says('App_LoadingStatus', { Status: 'Frame_Ready' })
    expect(heard()).toEqual([{ id: 'Host_PostmessageReady', values: {}, origin: ORIGIN }])
    expect(collabora.state.value).toBe('loading')

    says('App_LoadingStatus', { Status: 'Document_Loaded' })
    expect(collabora.state.value).toBe('ready')
  })

  it.each([
    ['App_LoadingStatus', { Status: 'Failed' }, 'failed'],
    ['Action_Load_Resp', { success: false }, 'failed'],
    ['Session_Closed', { Reason: 'idle' }, 'closed'],
  ])('reports %s %o as %s', (id, values, state) => {
    says(id, values)
    expect(collabora.state.value).toBe(state)
  })

  it('listens to the editor alone', () => {
    says('App_LoadingStatus', { Status: 'Failed' }, { origin: 'https://evil.example.test' })
    says('App_LoadingStatus', { Status: 'Failed' }, { source: { postMessage: vi.fn() } })
    window.dispatchEvent(new MessageEvent('message', { data: 'not json', origin: ORIGIN }))

    expect(collabora.state.value).toBe('loading')
  })

  it('does not ask for a save when nothing changed', async () => {
    says('App_LoadingStatus', { Status: 'Document_Loaded' })

    await expect(collabora.save()).resolves.toBe(true)
    expect(heard()).toEqual([])
  })

  it.each([true, false])('saves once and passes on whether it worked (%s)', async (success) => {
    openChanged()
    const first = collabora.save()
    const second = collabora.save()
    expect(collabora.isSaving.value).toBe(true)
    expect(heard().map((message) => message.id)).toEqual(['Action_Save'])

    says('Action_Save_Resp', { success })

    await expect(Promise.all([first, second])).resolves.toEqual([success, success])
    expect(collabora.isSaving.value).toBe(false)
  })

  it('does not wait for ever for a save, and not at all once the editor is gone', async () => {
    openChanged()
    const unanswered = collabora.save()
    vi.advanceTimersByTime(30_000)
    await expect(unanswered).resolves.toBe(false)

    const interrupted = collabora.save()
    says('Session_Closed')
    await expect(interrupted).resolves.toBe(false)
    await expect(collabora.save()).resolves.toBe(false)
  })

  it('hands over the next access before the editor warns about the end of this one', async () => {
    const expiresAt = Date.now() + 2 * HOUR
    renew.mockResolvedValue({ token: 'second', expiresAt })
    collabora.keepAccess({ token: 'first', expiresAt: Date.now() + HOUR })

    await vi.advanceTimersByTimeAsync(39 * 60 * 1000)
    expect(renew).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(60 * 1000)

    expect(renew).toHaveBeenCalledOnce()
    expect(heard()).toEqual([
      {
        id: 'Reset_Access_Token',
        values: { token: 'second', ttl: String(expiresAt) },
        origin: ORIGIN,
      },
    ])
  })

  it('tries again when the editor asks for the access that could not be renewed', async () => {
    renew.mockRejectedValueOnce(new Error('offline'))
    renew.mockResolvedValue({ token: 'second', expiresAt: Date.now() + HOUR })

    says('App_TokenExpiring')
    await vi.advanceTimersByTimeAsync(0)
    expect(heard()).toEqual([])

    says('App_TokenExpiring')
    await vi.advanceTimersByTimeAsync(0)
    expect(heard().map((message) => message.id)).toEqual(['Reset_Access_Token'])
  })

  it('passes on that the person closed the editor, and stops with its page', () => {
    says('UI_Close')
    expect(onClose).toHaveBeenCalledOnce()

    scope.stop()
    says('UI_Close')
    expect(onClose).toHaveBeenCalledOnce()
  })
})
