import { describe, expect, it, vi } from 'vitest'
import { pageWithinRange } from '@/services/api/salesPartnersApi'

function answer(users: unknown[], total: number, page: number, perPage = 50) {
  return { users, total, page, perPage }
}

describe('pageWithinRange', () => {
  it('takes a page that holds somebody as it is', async () => {
    const fetch = vi.fn().mockResolvedValue(answer(['ada'], 120, 2))

    expect(await pageWithinRange(fetch, 2)).toEqual(answer(['ada'], 120, 2))
    expect(fetch.mock.calls).toEqual([[2]])
  })

  it('asks for the last page that holds somebody when the asked one is past the end', async () => {
    const fetch = vi
      .fn()
      .mockResolvedValueOnce(answer([], 120, 5))
      .mockResolvedValueOnce(answer(['amy'], 120, 3))

    expect(await pageWithinRange(fetch, 5)).toEqual(answer(['amy'], 120, 3))
    expect(fetch.mock.calls).toEqual([[5], [3]])
  })

  it('takes an empty first page as it is: nobody is there', async () => {
    const fetch = vi.fn().mockResolvedValue(answer([], 0, 1))

    expect(await pageWithinRange(fetch, 1)).toEqual(answer([], 0, 1))
    expect(fetch.mock.calls).toEqual([[1]])
  })

  it('asks once more and no further', async () => {
    const fetch = vi
      .fn()
      .mockResolvedValueOnce(answer([], 60, 3))
      .mockResolvedValueOnce(answer([], 10, 2))

    expect(await pageWithinRange(fetch, 3)).toEqual(answer([], 10, 2))
    expect(fetch.mock.calls).toEqual([[3], [2]])
  })
})
