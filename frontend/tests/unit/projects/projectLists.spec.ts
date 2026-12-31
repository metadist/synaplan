import { beforeEach, describe, expect, it, vi } from 'vitest'
import { projectBoardApi } from '@/services/api/projectBoardApi'
import { projectsApi } from '@/services/api/projectsApi'

const httpClient = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/httpClient', () => ({ httpClient }))

const KITCHEN = '11111111-1111-1111-1111-111111111111'

describe('the lists of a project, asked for in parts', () => {
  beforeEach(() => httpClient.mockReset())

  it('asks for the first part without a place, and for the next one with the place it was given', async () => {
    httpClient.mockResolvedValue({ success: true, items: [], next: '1-40', openLeft: true })
    const signal = new AbortController().signal

    expect(await projectBoardApi.items(KITCHEN, null, signal)).toEqual({
      items: [],
      next: '1-40',
      openLeft: true,
    })
    await projectBoardApi.items(KITCHEN, '1-40')

    const [first, second] = httpClient.mock.calls
    expect(first[0]).toBe(`/api/v1/projects/${KITCHEN}/items`)
    expect(first[1]).toMatchObject({ params: undefined, signal })
    expect(second[1]).toMatchObject({ params: { after: '1-40' } })
  })

  it('takes the list of a server that knows no parts as whole', async () => {
    httpClient.mockResolvedValue({ success: true, items: [] })
    expect(await projectBoardApi.items(KITCHEN)).toEqual({ items: [], next: null, openLeft: false })

    httpClient.mockResolvedValue({ success: true, sources: [] })
    expect(await projectsApi.listSources(KITCHEN)).toEqual({ sources: [], next: null })
  })

  it('takes calendar files and the export as off from a server that does not name them', async () => {
    httpClient.mockResolvedValue({ success: true, projects: [], board: true })
    expect(await projectsApi.list()).toEqual({
      projects: [],
      canCreate: true,
      board: true,
      calendarFiles: false,
      export: false,
    })

    httpClient.mockResolvedValue({ success: true, projects: [], board: true, calendarFiles: true })
    expect((await projectsApi.list()).calendarFiles).toBe(true)
  })

  it('asks for the files in the same way', async () => {
    httpClient.mockResolvedValue({ success: true, sources: [], next: '812' })
    expect((await projectsApi.listSources(KITCHEN)).next).toBe('812')
    await projectsApi.listSources(KITCHEN, '812')

    expect(httpClient.mock.calls.map((call) => call[1].params)).toEqual([
      undefined,
      { after: '812' },
    ])
  })
})
