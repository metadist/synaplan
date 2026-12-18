import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useMessageReport } from '@/composables/useMessageReport'

const toast = { error: vi.fn(), success: vi.fn() }
const submitContentReport = vi.fn()

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => toast }))
vi.mock('@/services/api/moderationApi', () => ({
  submitContentReport: (...args: unknown[]) => submitContentReport(...args),
  reportErrorKey: () => 'moderation.report.tooMany',
}))

describe('useMessageReport', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('reports the message it was opened for, closes, and thanks the person', async () => {
    submitContentReport.mockResolvedValueOnce({ kind: 'ai_output' })
    const report = useMessageReport()
    report.openFor(12)
    expect(report.open.value).toBe(true)

    await report.submit({ reason: 'inaccurate', details: '' })

    expect(submitContentReport).toHaveBeenCalledWith({
      contentType: 'message',
      contentId: 12,
      reason: 'inaccurate',
      details: null,
    })
    expect(report.open.value).toBe(false)
    expect(report.submitting.value).toBe(false)
    expect(toast.success).toHaveBeenCalledWith('moderation.report.ai.success')
  })

  it('names the review when the server took it as shared content', async () => {
    submitContentReport.mockResolvedValueOnce({ kind: 'shared_content' })
    const report = useMessageReport()
    report.openFor(12)
    await report.submit({ reason: 'spam', details: 'ads' })
    expect(toast.success).toHaveBeenCalledWith('moderation.report.shared.success')
  })

  it('keeps the dialog open and says why when the report fails', async () => {
    submitContentReport.mockRejectedValueOnce(new Error('x'))
    const report = useMessageReport()
    report.openFor(12)
    await report.submit({ reason: 'other', details: '' })
    expect(report.open.value).toBe(true)
    expect(report.submitting.value).toBe(false)
    expect(toast.error).toHaveBeenCalledWith('moderation.report.tooMany')
  })

  it('sends nothing once the dialog was closed', async () => {
    const report = useMessageReport()
    report.openFor(12)
    report.close()
    await report.submit({ reason: 'other', details: '' })
    expect(submitContentReport).not.toHaveBeenCalled()
  })
})
