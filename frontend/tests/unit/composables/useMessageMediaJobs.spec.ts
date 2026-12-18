import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { MediaJobInfo, Message } from '@/stores/history'

const history = {
  messages: [] as Message[],
  reconcileMessage: vi.fn(async () => {}),
}
const taximeter = {
  active: false,
  refreshAfterSettlement: vi.fn(),
  seedFromHistory: vi.fn(),
}
const applyMediaJobUpdateToMessage = vi.fn()

vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/usageTaximeter', () => ({ useUsageTaximeterStore: () => taximeter }))
vi.mock('@/utils/chatErrorDisplay', () => ({
  chatErrorSuggestsOtherModel: (reason: string) => reason === 'provider_down',
}))
vi.mock('@/utils/messageMapper', () => ({
  applyMediaJobUpdateToMessage: (...args: unknown[]) => applyMediaJobUpdateToMessage(...args),
}))

const { useMessageMediaJobs } = await import('@/composables/useMessageMediaJobs')

function message(over: Partial<Message> = {}): Message {
  return { id: 'm1', backendMessageId: 31, ...over } as Message
}

beforeEach(() => {
  vi.clearAllMocks()
  taximeter.active = false
})

describe('useMessageMediaJobs', () => {
  it('stores progress without reconciling', () => {
    const row = message()
    const job = { jobId: 'j', state: 'running' } as MediaJobInfo
    useMessageMediaJobs().onUpdate(row, job)
    expect(row.mediaJob).toBe(job)
    expect(history.reconcileMessage).not.toHaveBeenCalled()
  })

  it('shows a failure once and reconciles the message', () => {
    const row = message()
    const job = {
      jobId: 'j',
      state: 'failed',
      errorReason: 'provider_down',
      error: 'Render failed',
    } as MediaJobInfo
    const jobs = useMessageMediaJobs()
    jobs.onUpdate(row, job)
    jobs.onUpdate(row, job)
    expect(row.errorReason).toBe('provider_down')
    expect(row.canRetryModel).toBe(true)
    expect(row.errorMessage).toBe('Render failed')
    expect(history.reconcileMessage).toHaveBeenCalledTimes(1)
  })

  it('keeps an error the message already shows', () => {
    const row = message({ errorReason: 'quota', errorMessage: 'Earlier' })
    useMessageMediaJobs().onUpdate(row, {
      state: 'failed',
      errorReason: 'x',
      error: 'y',
    } as MediaJobInfo)
    expect(row.errorReason).toBe('quota')
    expect(row.errorMessage).toBe('Earlier')
  })

  it('appends the result and reconciles when the taximeter is off', () => {
    const row = message({ mediaJob: { jobId: 'j9' } as MediaJobInfo })
    useMessageMediaJobs().onCompleted(row, { url: '/f.mp4', type: 'video' })
    expect(applyMediaJobUpdateToMessage).toHaveBeenCalledWith(row, {
      job_id: 'j9',
      type: 'video',
      state: 'done',
      file: { url: '/f.mp4', type: 'video' },
    })
    expect(history.reconcileMessage).toHaveBeenCalledWith('m1', 31)
  })

  it('leaves the reconcile to the settlement refresh when the taximeter is on', async () => {
    taximeter.active = true
    const row = message()
    useMessageMediaJobs().onCompleted(row, { url: '/i.png', type: 'image' })
    expect(history.reconcileMessage).not.toHaveBeenCalled()
    const settle = taximeter.refreshAfterSettlement.mock.calls[0][0] as () => void
    settle()
    await Promise.resolve()
    await Promise.resolve()
    expect(history.reconcileMessage).toHaveBeenCalledWith('m1', 31)
    expect(taximeter.seedFromHistory).toHaveBeenCalled()
  })

  it('has nothing to reconcile for a message without a backend id', () => {
    taximeter.active = false
    useMessageMediaJobs().onCompleted(message({ backendMessageId: undefined }), {
      url: '/i.png',
      type: 'image',
    })
    expect(taximeter.refreshAfterSettlement).toHaveBeenCalledWith(undefined)
    expect(history.reconcileMessage).not.toHaveBeenCalled()
  })
})
