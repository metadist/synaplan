import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SharedChatReport from '@/components/chat/SharedChatReport.vue'
import { submitPublicChatReport } from '@/services/api/moderationApi'
import { ApiError } from '@/services/api/httpClient'

const { success, error, auth } = vi.hoisted(() => ({
  success: vi.fn(),
  error: vi.fn(),
  auth: { isAuthenticated: false },
}))

vi.mock('@/services/api/moderationApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/moderationApi')>()),
  submitPublicChatReport: vi.fn(),
}))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ success, error }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))

const mountReport = () =>
  mount(SharedChatReport, {
    props: { token: 'tok_123' },
    global: { stubs: { Teleport: true, Transition: false } },
  })

async function report(wrapper: ReturnType<typeof mountReport>, email = '') {
  await wrapper.get('[data-testid="btn-shared-chat-report"]').trigger('click')
  await wrapper.get('[data-testid="report-reason-harassment"] input').setValue(true)
  if (email) await wrapper.get('[data-testid="input-report-email"]').setValue(email)
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

describe('SharedChatReport', () => {
  beforeEach(() => {
    vi.mocked(submitPublicChatReport).mockReset()
    success.mockReset()
    error.mockReset()
    auth.isAuthenticated = false
  })

  it('lets a visitor report with an address and promises a reply', async () => {
    vi.mocked(submitPublicChatReport).mockResolvedValue({ success: true })
    const wrapper = mountReport()

    await report(wrapper, 'visitor@example.com')

    expect(submitPublicChatReport).toHaveBeenCalledWith('tok_123', {
      reason: 'harassment',
      details: null,
      email: 'visitor@example.com',
    })
    expect(success).toHaveBeenCalledWith(expect.stringContaining('email you the decision'))
    expect(wrapper.find('[data-testid="modal-report-content"]').exists()).toBe(false)
  })

  it('promises no reply to a visitor without an address', async () => {
    vi.mocked(submitPublicChatReport).mockResolvedValue({ success: true })
    const wrapper = mountReport()

    await report(wrapper)

    expect(success).toHaveBeenCalledWith('Thank you. We review your report.')
  })

  it('does not ask a signed-in person for an address', async () => {
    auth.isAuthenticated = true
    const wrapper = mountReport()
    await wrapper.get('[data-testid="btn-shared-chat-report"]').trigger('click')

    expect(wrapper.find('[data-testid="input-report-email"]').exists()).toBe(false)
  })

  it.each([
    [new ApiError(400, 'You cannot report your own chat.', 'own_content'), 'your own chat'],
    [new ApiError(404, 'Content not found'), 'no longer shared'],
    [new ApiError(429, 'Too many reports'), 'Too many reports'],
    [new Error('boom'), 'Could not submit the report'],
  ])('keeps the form open and explains a failure in the UI language (%s)', async (err, text) => {
    vi.mocked(submitPublicChatReport).mockRejectedValue(err)
    const wrapper = mountReport()

    await report(wrapper)

    expect(error).toHaveBeenCalledWith(expect.stringContaining(text))
    expect(error).not.toHaveBeenCalledWith('boom')
    expect(wrapper.find('[data-testid="modal-report-content"]').exists()).toBe(true)
  })
})
