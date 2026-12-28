import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AddSourceDialog from '@/components/projects/AddSourceDialog.vue'
import { ApiError } from '@/services/api/httpClient'
import { projectsApi } from '@/services/api/projectsApi'
import { englishI18n, RESET_AT } from './fixtures'

vi.mock('@/services/api/projectsApi', () => ({ projectsApi: { addSource: vi.fn() } }))

/** What the account can do about a used-up limit: buy a larger plan, here. */
const plan = vi.hoisted(() => ({ billing: true, canBuy: true, level: 'NEW' }))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: plan.level }) }))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ billing: { enabled: plan.billing } }),
}))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => plan.canBuy }))

const api = vi.mocked(projectsApi)

async function openText() {
  const wrapper = mount(AddSourceDialog, {
    props: { open: false, projectId: 'p1', kind: 'text' as const },
    global: { plugins: [englishI18n()], stubs: { teleport: true } },
  })
  await wrapper.setProps({ open: true })
  await wrapper.find('[data-testid="input-project-source-text-title"]').setValue('Offer')
  await wrapper.find('[data-testid="input-project-source-text"]').setValue('480 €')
  return wrapper
}

/** What the dialog says when the server answers this. */
async function said(answer: Error): Promise<string> {
  api.addSource.mockRejectedValue(answer)
  const wrapper = await openText()
  await wrapper.find('form').trigger('submit')
  await flushPromises()
  const text = wrapper.find('[data-testid="text-project-add-source-error"]').text()
  wrapper.unmount()
  return text
}

describe('AddSourceDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('hands on what was added', async () => {
    const result = { sources: [], errors: [] }
    api.addSource.mockResolvedValue(result)
    const wrapper = await openText()
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(api.addSource).toHaveBeenCalledWith('p1', {
      type: 'text',
      title: 'Offer',
      text: '480 €',
    })
    expect(wrapper.emitted('added')).toEqual([[result]])
    wrapper.unmount()
  })

  it.each([
    [409, 'project_full', 'The project has reached its limit of files.'],
    [
      409,
      'storage_full',
      'Your storage is full. Delete files or move to a larger plan for more space.',
    ],
    [422, 'text_too_long', 'This text is too long. Save it as a file and upload that.'],
    [422, undefined, 'Please check your input.'],
    [
      429,
      'rate_limited',
      'Your limit for reading files is used up. Move to a larger plan to have more files read.',
    ],
    // A server that is older than this page gives no code.
    [429, undefined, 'Your limit for reading files or your usage budget is used up.'],
    [409, undefined, 'This could not be added.'],
    [500, undefined, 'This could not be added.'],
  ])('says a refusal in its own words: %i %s', async (status, code, sentence) => {
    expect(await said(new ApiError(status, 'A sentence of the server', code))).toBe(sentence)
  })

  it('says when a limit that comes back is free again', async () => {
    const refusal = new ApiError(429, 'A sentence of the server', 'rate_limited', {
      resetAt: RESET_AT,
    })
    expect(await said(refusal)).toMatch(
      /^Your limit for reading files is used up for now\. Files can be read again from Jan 15, 2027, /
    )
  })

  it('says so when the server is not reached', async () => {
    expect(await said(new TypeError('Failed to fetch'))).toBe('This could not be added.')
  })
})
