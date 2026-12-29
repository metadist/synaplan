import { describe, it, expect, beforeEach, vi } from 'vitest'
import { getMemoryById } from '@/services/api/userMemoriesApi'
import { ApiError, httpClient } from '@/services/api/httpClient'

// The real ApiError is kept: the lookup tells "there is no such memory"
// (404) from "the server could not be asked" by its status.
vi.mock('@/services/api/httpClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/httpClient')>()),
  httpClient: vi.fn(),
}))

describe('getMemoryById', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('returns the memory', async () => {
    const memory = {
      id: 42,
      category: 'preferences',
      key: 'favorite_color',
      value: 'green',
      source: 'user_edited' as const,
      messageId: null,
      created: 1,
      updated: 2,
    }
    vi.mocked(httpClient).mockResolvedValue(memory)

    await expect(getMemoryById(42)).resolves.toEqual(memory)
    expect(httpClient).toHaveBeenCalledWith('/api/v1/user/memories/42', {
      schema: expect.any(Object),
    })
  })

  it('returns null when the server says there is no such memory', async () => {
    vi.mocked(httpClient).mockRejectedValue(new ApiError(404, 'Memory not found'))

    await expect(getMemoryById(42)).resolves.toBeNull()
  })

  it('throws when the server could not be asked, so the memory is not taken for gone', async () => {
    vi.mocked(httpClient).mockRejectedValue(new ApiError(503, 'Service unavailable'))
    await expect(getMemoryById(42)).rejects.toBeInstanceOf(ApiError)

    vi.mocked(httpClient).mockRejectedValue(new TypeError('Failed to fetch'))
    await expect(getMemoryById(42)).rejects.toBeInstanceOf(TypeError)
  })
})
