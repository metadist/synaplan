import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { useSourceRefusal, type SourceRefusal } from '@/composables/useSourceRefusal'
import { ApiError } from '@/services/api/httpClient'
import { englishI18n } from './fixtures'

const error = vi.fn()
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: 'NEW' }) }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing: { enabled: true } }) }))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => true }))

const OTHERWISE = 'projects.files.errorUpload'

function refusalOfAProject(): SourceRefusal {
  let refusal!: SourceRefusal
  const Host = defineComponent({
    setup() {
      refusal = useSourceRefusal()
      return () => h('div')
    },
  })
  mount(Host, { global: { plugins: [englishI18n()] } }).unmount()
  return refusal
}

describe('useSourceRefusal', () => {
  beforeEach(() => error.mockClear())

  it.each([
    [409, 'project_full', 'The project has reached its limit of files.'],
    [422, 'text_too_long', 'This text is too long. Save it as a file and upload that.'],
    [413, undefined, 'These files are too large to upload together.'],
    [422, undefined, 'Please check your input.'],
    [500, undefined, 'The files could not be uploaded.'],
    // The reasons every file can have come first.
    [
      429,
      'rate_limited',
      'Your limit for reading files is used up. Move to a larger plan to have more files read.',
    ],
    [
      409,
      'storage_full',
      'Your storage is full. Delete files or move to a larger plan for more space.',
    ],
  ])('says a refusal of a project in its own words: %i %s', (status, code, sentence) => {
    const refusal = refusalOfAProject()
    const refused = new ApiError(status, 'A sentence of the server', code)

    expect(refusal.ofRequest(refused, OTHERWISE)).toBe(sentence)
    refusal.sayRequest(refused, OTHERWISE)
    expect(error.mock.calls[0][0]).toBe(sentence)
  })

  it('says its own sentence for what is no answer of the server', () => {
    expect(refusalOfAProject().ofRequest(new TypeError('Failed to fetch'), OTHERWISE)).toBe(
      'The files could not be uploaded.'
    )
  })
})
