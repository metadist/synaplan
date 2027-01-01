import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref, shallowRef, type EffectScope } from 'vue'
import { useCollaboraFrame, type CollaboraAccess } from '@/composables/useCollaboraFrame'

const ORIGIN = 'https://office.example.test'
const HOUR = 60 * 60 * 1000

describe('useCollaboraFrame', () => {
  const editor = { postMessage: vi.fn() }
  const onClose = vi.fn()
  const renew = vi.fn<() => Promise<CollaboraAccess>>()
  const frame = shallowRef<HTMLIFrameElement | null>(null)
  let scope: EffectScope
  let collabora: ReturnType<typeof useCollaboraFrame>

  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
    frame.value = { contentWindow: editor } as unknown as HTMLIFrameElement
    scope = effectScope()
    collabora = scope.run(() =>
      useCollaboraFrame({
        frame,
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

  /** What the editor says when a save worked, in this order. */
  const savesIt = (): void => {
    says('Action_Save_Resp', { success: true })
    says('Doc_ModifiedStatus', { Modified: false })
    says('Doc_LastModifiedTime')
  }

  const openChanged = (): void => {
    says('App_LoadingStatus', { Status: 'Document_Loaded' })
    says('Doc_ModifiedStatus', { Modified: true })
  }

  it('tells the editor that the page listens, and is ready once the document is loaded', () => {
    says('App_LoadingStatus', { Status: 'Frame_Ready' })
    expect(heard()).toEqual([
      { id: 'Host_PostmessageReady', values: {}, origin: ORIGIN },
      {
        id: 'Disable_Default_UIAction',
        values: { action: 'UI_Close', disable: true },
        origin: ORIGIN,
      },
    ])
    expect(collabora.state.value, 'it may ask for a password now').toBe('opening')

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

  const saves = (): number => heard().filter((message) => message.id === 'Action_Save').length

  const isDone = async (saving: Promise<boolean>): Promise<boolean> => {
    const pending = Symbol('pending')
    return (await Promise.race([saving, Promise.resolve(pending)])) !== pending
  }

  it.each([true, false])('saves once and passes on whether it worked (%s)', async (success) => {
    openChanged()
    const first = collabora.save()
    const second = collabora.save()
    expect(collabora.isSaving.value).toBe(true)
    expect(saves()).toBe(1)

    if (success) savesIt()
    else says('Action_Save_Resp', { success })

    await expect(Promise.all([first, second])).resolves.toEqual([success, success])
    expect(collabora.isSaving.value).toBe(false)
  })

  it('counts a document as saved when the server has it, not when it is written out', async () => {
    openChanged()
    const saving = collabora.save()
    says('Doc_LastModifiedTime')
    says('Action_Save_Resp', { success: true })
    says('Doc_ModifiedStatus', { Modified: false })
    await vi.advanceTimersByTimeAsync(0)
    expect(await isDone(saving)).toBe(false)
    expect(collabora.isUnstored.value).toBe(true)
    // A second person asking now waits for the same answer.
    expect(await isDone(collabora.save())).toBe(false)

    says('Doc_LastModifiedTime')
    await expect(saving).resolves.toBe(true)
  })

  it('knows that the editor saved by itself once the server has it', async () => {
    openChanged()
    says('Doc_ModifiedStatus', { Modified: false })
    expect(collabora.isUnstored.value).toBe(true)

    says('Doc_LastModifiedTime')
    expect(collabora.isUnstored.value).toBe(false)
    await expect(collabora.save()).resolves.toBe(true)
    expect(saves()).toBe(0)
  })

  it('takes a document that is called unmodified twice for one version', async () => {
    openChanged()
    says('Doc_ModifiedStatus', { Modified: false })
    says('Doc_LastModifiedTime')
    says('Doc_ModifiedStatus', { Modified: false })
    expect(collabora.isUnstored.value).toBe(false)

    says('Doc_ModifiedStatus', { Modified: true })
    says('Doc_ModifiedStatus', { Modified: false })
    expect(collabora.isUnstored.value).toBe(true)
    says('Doc_LastModifiedTime')
    expect(collabora.isUnstored.value).toBe(false)
  })

  it('does not take the answer about an older version for what was typed since', async () => {
    openChanged()
    says('Doc_ModifiedStatus', { Modified: false })
    // The first version is on its way. Two more are written out before it is there.
    for (let version = 0; version < 2; version++) {
      says('Doc_ModifiedStatus', { Modified: true })
      says('Doc_ModifiedStatus', { Modified: false })
    }
    const saving = collabora.save()
    says('Action_Save_Resp', { success: true })
    says('Doc_LastModifiedTime')
    expect(await isDone(saving)).toBe(false)
    expect(collabora.isUnstored.value).toBe(true)

    savesIt()
    await expect(saving).resolves.toBe(true)
    expect(collabora.isUnstored.value).toBe(false)
  })

  it('asks for a save the editor cannot skip until the server has everything', async () => {
    openChanged()
    const unanswered = collabora.save()
    says('Doc_ModifiedStatus', { Modified: false })
    vi.advanceTimersByTime(30_000)
    await expect(unanswered).resolves.toBe(false)

    // The editor has nothing new to save, and the server took nothing.
    const again = collabora.save()
    expect(saves()).toBe(2)
    expect(heard().at(-1)?.values).toMatchObject({ DontSaveIfUnmodified: false })
    savesIt()
    await expect(again).resolves.toBe(true)
  })

  it('saves again what was typed while it saved', async () => {
    openChanged()
    const saving = collabora.save()
    says('Action_Save_Resp', { success: true })
    says('Doc_ModifiedStatus', { Modified: false })
    says('Doc_ModifiedStatus', { Modified: true })
    says('Doc_LastModifiedTime')
    await vi.advanceTimersByTimeAsync(0)
    expect(await isDone(saving)).toBe(false)
    expect(saves()).toBe(2)

    savesIt()
    await expect(saving).resolves.toBe(true)
    expect(saves()).toBe(2)
  })

  it('does not save for ever when somebody goes on typing', async () => {
    openChanged()
    const saving = collabora.save()
    for (let round = 0; round < 10; round++) {
      says('Doc_ModifiedStatus', { Modified: true })
      says('Action_Save_Resp', { success: true })
      says('Doc_LastModifiedTime')
      await vi.advanceTimersByTimeAsync(0)
    }

    await expect(saving).resolves.toBe(false)
    expect(saves()).toBe(5)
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

  it.each(['App_TokenExpiring', 'App_TokenExpired'])('renews the access on %s', async (id) => {
    renew.mockResolvedValue({ token: 'second', expiresAt: Date.now() + HOUR })
    says(id)
    await vi.advanceTimersByTimeAsync(0)
    expect(heard().map((message) => message.id)).toEqual(['Reset_Access_Token'])
  })

  it('renews nothing for a frame that is gone', async () => {
    collabora.keepAccess({ token: 'first', expiresAt: Date.now() + HOUR })
    frame.value = null
    await vi.advanceTimersByTimeAsync(2 * HOUR)
    collabora.keepAccess({ token: 'first', expiresAt: Date.now() + HOUR })
    await vi.advanceTimersByTimeAsync(2 * HOUR)
    expect(renew).not.toHaveBeenCalled()
  })

  it('gives an access that arrives late to nobody, and asks for no other', async () => {
    let arrive: (access: CollaboraAccess) => void = () => undefined
    renew.mockReturnValue(new Promise((resolve) => (arrive = resolve)))
    says('App_TokenExpiring')
    frame.value = null
    arrive({ token: 'second', expiresAt: Date.now() + HOUR })
    await vi.advanceTimersByTimeAsync(2 * HOUR)

    expect(heard()).toEqual([])
    expect(renew).toHaveBeenCalledOnce()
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
