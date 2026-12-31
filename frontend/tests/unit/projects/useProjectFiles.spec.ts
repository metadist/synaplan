import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, ref, type Ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { useProjectFiles, type ProjectFiles } from '@/composables/useProjectFiles'
import {
  projectsApi,
  type AddSourcesResult,
  type ProjectSourcesPart,
} from '@/services/api/projectsApi'
import { ApiError } from '@/services/api/httpClient'
import { englishI18n, filesPart, projectFile, RESET_AT } from './fixtures'

const push = vi.fn()
const error = vi.fn()
const info = vi.fn()
/** How long a sentence about the limit stays. */
const LIMIT_TOAST_MS = 10000

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ push, error, info }),
}))

vi.mock('@/services/api/projectsApi', () => ({
  projectsApi: {
    listSources: vi.fn(),
    addFiles: vi.fn(),
    moveSource: vi.fn(),
    renameGroup: vi.fn(),
    refreshSource: vi.fn(),
    readSources: vi.fn(),
    removeSource: vi.fn(),
  },
}))

vi.mock('@/services/api/httpClient', () => {
  class ApiError extends Error {
    constructor(
      public status: number,
      message: string,
      public code?: string,
      public details?: Record<string, unknown>
    ) {
      super(message)
    }
  }
  return { ApiError }
})

/** What the account can do about a used-up limit: buy a larger plan, here. */
const plan = vi.hoisted(() => ({ billing: true, canBuy: true, level: 'NEW' }))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: plan.level }) }))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ billing: { enabled: plan.billing } }),
}))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => plan.canBuy }))

const api = vi.mocked(projectsApi)

/** What the server says of a file it did not read because the limit is used up. */
const OVER_LIMIT = { error: 'Rate limit exceeded for FILE_ANALYSIS', code: 'rate_limited' }

function photos(count: number): File[] {
  return Array.from({ length: count }, (_, i) => new File(['x'], `IMG_${i}.jpg`))
}

async function openPage(
  projectId: Ref<string>
): Promise<{ files: ProjectFiles; leave: () => void }> {
  let files!: ProjectFiles
  const Host = defineComponent({
    setup() {
      files = useProjectFiles(projectId)
      return () => h('div')
    },
  })
  const page = mount(Host, { global: { plugins: [englishI18n()] } })
  await flushPromises()
  return { files, leave: () => page.unmount() }
}

async function start(projectId: Ref<string> = ref('p1')): Promise<ProjectFiles> {
  return (await openPage(projectId)).files
}

describe('useProjectFiles', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    api.listSources.mockResolvedValue(filesPart([]))
    api.addFiles.mockImplementation(async (_id, part) => ({
      sources: part.map((_file, i) => projectFile({ id: Math.random() + i, state: 'ready' })),
      errors: [],
    }))
  })

  it('sends a drop of 150 photos in requests of 20', async () => {
    const files = await start()
    await files.upload(photos(150))

    expect(api.addFiles).toHaveBeenCalledTimes(8)
    const sizes = api.addFiles.mock.calls.map((call) => call[1].length)
    expect(sizes).toEqual([20, 20, 20, 20, 20, 20, 20, 10])
    expect(files.count.value).toBe(150)
    expect(files.uploading.value).toBeNull()
  })

  it('stops the upload when the project is full and says so once', async () => {
    api.addFiles.mockRejectedValueOnce(
      new ApiError(409, 'A project holds at most 5 sources', 'project_full')
    )
    const files = await start()
    await files.upload(photos(45))

    expect(api.addFiles).toHaveBeenCalledTimes(1)
    expect(error).toHaveBeenCalledTimes(1)
    expect(error).toHaveBeenCalledWith('The project has reached its limit of files.')
  })

  it.each([
    [
      409,
      'storage_full',
      'Your storage is full. Delete files or move to a larger plan for more space.',
    ],
    [413, undefined, 'These files are too large to upload together.'],
    [422, undefined, 'Please check your input.'],
    // A server that is older than this page gives no code.
    [429, undefined, 'Your limit for reading files or your usage budget is used up.'],
    [409, undefined, 'The files could not be uploaded.'],
  ])('says a refused upload in its own words: %i %s', async (status, code, sentence) => {
    api.addFiles.mockRejectedValueOnce(new ApiError(status, 'A sentence of the server', code))
    const files = await start()
    await files.upload(photos(1))
    // A sentence about the limit or the storage stays longer than a short one.
    const aboutLimit = status === 429 || code === 'storage_full'
    expect(error.mock.calls).toEqual([aboutLimit ? [sentence, LIMIT_TOAST_MS] : [sentence]])
  })

  it('says that an upload failed from another page too, and sends what waits for that one', async () => {
    let refuse: (reason: unknown) => void = () => undefined
    api.addFiles.mockImplementationOnce(() => new Promise((_done, no) => (refuse = no)))
    const project = ref('p1')
    const files = await start(project)
    const first = files.upload(photos(25))
    project.value = 'p2'
    await flushPromises()
    const second = files.upload(photos(1))
    refuse(new ApiError(409, 'A project holds at most 5 sources', 'project_full'))
    await Promise.all([first, second])

    // "The project is full" would be taken for the one on the page.
    expect(error.mock.calls).toEqual([['The files could not be uploaded.']])
    expect(api.addFiles.mock.calls.map((call) => [call[0], call[1].length])).toEqual([
      ['p1', 20],
      ['p2', 1],
    ])
    expect(files.count.value).toBe(1)
  })

  it('names a file that was refused after its page was left', async () => {
    const page = await openPage(ref('p1'))
    let answer: (result: AddSourcesResult) => void = () => undefined
    api.addFiles.mockImplementationOnce(() => new Promise((done) => (answer = done)))
    const sent = page.files.upload(photos(1))
    page.leave()
    answer({ sources: [], errors: [{ filename: 'IMG_0.jpg', error: 'File is empty' }] })
    await sent

    expect(error).toHaveBeenCalledOnce()
    expect(error.mock.calls[0][0]).toContain('IMG_0.jpg')
  })

  it('goes on with the next request after another error', async () => {
    api.addFiles.mockRejectedValueOnce(new ApiError(500, ''))
    const files = await start()
    await files.upload(photos(45))

    expect(api.addFiles).toHaveBeenCalledTimes(3)
    expect(error).toHaveBeenCalledWith('The files could not be uploaded.')
    expect(files.count.value).toBe(25)
  })

  it('sends a second drop after the first instead of dropping it', async () => {
    const files = await start()
    const first = files.upload(photos(25))
    const second = files.upload(photos(5))
    expect(files.uploading.value).toEqual({ done: 0, total: 30 })
    await Promise.all([first, second])

    expect(api.addFiles.mock.calls.map((call) => call[1].length)).toEqual([20, 5, 5])
    expect(files.count.value).toBe(30)
    expect(files.uploading.value).toBeNull()
  })

  it('tells who sent a selection which files it added, also when it joins the line', async () => {
    const files = await start()
    const firstAdded = vi.fn()
    const secondAdded = vi.fn()
    const first = files.upload(photos(25), firstAdded)
    const second = files.upload(photos(5), secondAdded)
    await Promise.all([first, second])

    expect(firstAdded.mock.calls.map(([added]) => added.length)).toEqual([20, 5])
    expect(secondAdded.mock.calls.map(([added]) => added.length)).toEqual([5])
    const told = secondAdded.mock.calls[0][0].map((file: { id: number }) => file.id)
    expect(files.files.value.filter((file) => told.includes(file.id))).toHaveLength(5)
  })

  it('does not tell of files that went to a project the page has left', async () => {
    let add: (result: unknown) => void = () => undefined
    api.addFiles.mockImplementationOnce(
      () => new Promise((done) => (add = done as (result: unknown) => void))
    )
    const project = ref('p1')
    const files = await start(project)
    const added = vi.fn()
    const sent = files.upload(photos(1), added)
    project.value = 'p2'
    await flushPromises()
    add({ sources: [projectFile({ id: 99 })], errors: [] })
    await sent

    expect(added).not.toHaveBeenCalled()
  })

  it('names the first refused files and counts the rest', async () => {
    api.addFiles.mockImplementation(async (_id, part) => ({
      sources: [],
      errors: part.map((file) => ({
        filename: file.name,
        error: 'File type not allowed. Allowed: pdf, docx',
        code: 'type_refused',
      })),
    }))
    const files = await start()
    await files.upload(photos(25))

    expect(error.mock.calls.map((call) => call[0])).toEqual([
      'IMG_0.jpg, IMG_1.jpg, IMG_2.jpg and 22 more: this kind of file cannot be added.',
    ])
  })

  it('says with a refused file what is left to do about a limit that stays', async () => {
    api.addFiles.mockResolvedValue({
      sources: [],
      errors: [{ filename: 'free.pdf', ...OVER_LIMIT }],
    })
    const files = await start()
    await files.upload(photos(1))

    expect(error.mock.calls).toEqual([
      [
        'free.pdf: your limit for reading files is used up. Move to a larger plan to have more files read.',
        LIMIT_TOAST_MS,
      ],
    ])
  })

  it('says a used-up limit once for all the files it refused', async () => {
    api.addFiles.mockImplementation(async (_id, part) => ({
      sources: [],
      errors: part.map((file) => ({ filename: file.name, ...OVER_LIMIT, resetAt: RESET_AT })),
    }))
    const files = await start()
    await files.upload(photos(25))

    expect(error.mock.calls).toEqual([
      [
        expect.stringMatching(
          /^IMG_0\.jpg, IMG_1\.jpg, IMG_2\.jpg and 22 more: your limit for reading files is used up for now\. Files can be read again from Jan 15, 2027, /
        ),
        LIMIT_TOAST_MS,
      ],
    ])
  })

  it('still names a file that was refused for a reason of its own', async () => {
    api.addFiles.mockResolvedValue({
      sources: [],
      errors: [
        { filename: 'a.pdf', ...OVER_LIMIT },
        { filename: 'b.zip', error: 'File type not allowed', code: 'type_refused' },
        { filename: 'c.pdf', ...OVER_LIMIT },
      ],
    })
    const files = await start()
    await files.upload(photos(3))

    expect(error.mock.calls.map((call) => call[0])).toEqual([
      'a.pdf, c.pdf: your limit for reading files is used up. Move to a larger plan to have more files read.',
      'b.zip: this kind of file cannot be added.',
    ])
  })

  it('says the storage is full when the plan has no room left', async () => {
    api.addFiles.mockResolvedValue({
      sources: [],
      errors: [
        {
          filename: 'scan.pdf',
          error: 'Storage limit exceeded. You have 1 MB remaining, but the file is 4 MB.',
          code: 'storage_full',
        },
      ],
    })
    const files = await start()
    await files.upload(photos(1))

    expect(error.mock.calls.map((call) => call[0])).toEqual([
      'scan.pdf: your storage is full. Delete files or move to a larger plan for more space.',
    ])
  })

  it('never shows the English sentence of the server, also without a code', async () => {
    api.addFiles.mockResolvedValue({
      sources: [],
      errors: [{ filename: 'a.bin', error: 'Upload failed: disk full' }],
    })
    const files = await start()
    await files.upload(photos(1))

    expect(error.mock.calls.map((call) => call[0])).toEqual(['a.bin: the file could not be added.'])
  })

  it('does not lose an uploaded file to a list that was asked for before it', async () => {
    const files = await start()
    let answer!: (part: ProjectSourcesPart) => void
    api.listSources.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
    const loading = files.load()
    await files.upload(photos(2))
    const added = files.files.value
    api.listSources.mockResolvedValue(filesPart(added))

    answer(filesPart([]))
    await loading
    await flushPromises()

    expect(files.files.value).toEqual(added)
    expect(api.listSources).toHaveBeenCalledTimes(3)
  })

  it('says once where an upload was sorted, and Undo takes the files out again', async () => {
    const sorted = [
      projectFile({ id: 1, group: 'Bank' }),
      projectFile({ id: 2, group: 'Bank' }),
      projectFile({ id: 3, group: null }),
    ]
    api.addFiles.mockResolvedValueOnce({
      sources: sorted.map((f) => ({ ...f, group: null, sorting: true })),
      errors: [],
    })
    api.moveSource.mockImplementation(async (_p, id, group) => projectFile({ id, group }))
    const files = await start()
    await files.upload(photos(3))
    expect(push).not.toHaveBeenCalled()

    api.listSources.mockResolvedValue(filesPart(sorted))
    await files.load()
    await files.load()

    expect(push).toHaveBeenCalledTimes(1)
    const toast = push.mock.calls[0][0]
    expect(toast.message).toBe('Sorted into Bank')
    expect(toast.action.label).toBe('Undo')

    toast.action.onClick()
    await flushPromises()
    expect(api.moveSource.mock.calls).toEqual([
      ['p1', 1, null],
      ['p1', 2, null],
    ])
    expect(files.files.value.every((f) => f.group === null)).toBe(true)
  })

  it('moves several files and Undo puts each back where it was', async () => {
    api.listSources.mockResolvedValue(
      filesPart([
        projectFile({ id: 1, group: 'Tax' }),
        projectFile({ id: 2, group: null }),
        projectFile({ id: 3, group: 'Bank' }),
      ])
    )
    api.moveSource.mockImplementation(async (_p, id, group) => projectFile({ id, group }))
    const files = await start()
    await files.move([1, 2, 3], 'Bank')

    // The file that already stands in the group is left alone.
    expect(api.moveSource.mock.calls).toEqual([
      ['p1', 1, 'Bank'],
      ['p1', 2, 'Bank'],
    ])
    expect(push.mock.calls[0][0].message).toBe('Sorted into Bank')

    push.mock.calls[0][0].action.onClick()
    await flushPromises()
    expect(api.moveSource.mock.calls.slice(2)).toEqual([
      ['p1', 1, 'Tax'],
      ['p1', 2, null],
    ])
    expect(push).toHaveBeenCalledTimes(1)
  })

  it('undoes a move in the project it was made in, whichever is on the page', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, group: 'Tax' })]))
    api.moveSource.mockImplementation(async (_p, id, group) => projectFile({ id, group }))
    const project = ref('p1')
    const files = await start(project)
    await files.move([1], 'Bank')
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 8, group: 'Plans' })]))
    project.value = 'p2'
    await flushPromises()

    push.mock.calls[0][0].action.onClick()
    await flushPromises()

    expect(api.moveSource).toHaveBeenLastCalledWith('p1', 1, 'Tax')
    expect(error).not.toHaveBeenCalled()
    expect(files.files.value.map((f) => f.id)).toEqual([8])
  })

  it('says so when a move cannot be undone, also from another project', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, group: 'Tax' })]))
    api.moveSource.mockImplementationOnce(async (_p, id, group) => projectFile({ id, group }))
    const project = ref('p1')
    const files = await start(project)
    await files.move([1], 'Bank')
    project.value = 'p2'
    await flushPromises()

    api.moveSource.mockRejectedValue(new ApiError(500, ''))
    push.mock.calls[0][0].action.onClick()
    await flushPromises()

    expect(error).toHaveBeenCalledWith('Could not be moved. The file stays where it was.')
  })

  it('tells the list when a move was undone, so the rows go back at once', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, group: 'Tax' })]))
    api.moveSource.mockImplementation(async (_p, id, group) => projectFile({ id, group }))
    const files = await start()
    await files.move([1], 'Bank')
    expect(files.undone.value).toBe(0)

    push.mock.calls[0][0].action.onClick()
    await flushPromises()
    expect(files.undone.value).toBe(1)
    expect(files.files.value[0].group).toBe('Tax')
  })

  it('shows a move that is undone after its page was left and opened again', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, group: 'Tax' })]))
    api.moveSource.mockImplementation(async (_p, id, group) => projectFile({ id, group }))
    const before = await openPage(ref('p1'))
    await before.files.move([1], 'Bank')
    before.leave()
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, group: 'Bank' })]))
    const now = await start(ref('p1'))
    const other = await start(ref('p2'))
    expect(now.files.value[0].group).toBe('Bank')

    api.listSources.mockClear()
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, group: 'Tax' })]))
    push.mock.calls[0][0].action.onClick()
    await flushPromises()

    expect(now.files.value[0].group).toBe('Tax')
    expect(now.undone.value).toBe(1)
    // Only the page of that project reads its list again.
    expect(api.listSources).toHaveBeenCalledTimes(1)
    expect(other.undone.value).toBe(0)
  })

  it('leaves a file where it was when the move fails, and says so', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, group: 'Tax' })]))
    api.moveSource.mockRejectedValue(new ApiError(500, ''))
    const files = await start()
    await files.move([1], null)

    expect(files.files.value[0].group).toBe('Tax')
    expect(error).toHaveBeenCalledWith('Could not be moved. The file stays where it was.')
    expect(push).not.toHaveBeenCalled()
  })

  it('reads a long list part by part and shows it when it is whole', async () => {
    const answers: ((part: ProjectSourcesPart) => void)[] = []
    api.listSources.mockImplementation(() => new Promise((resolve) => answers.push(resolve)))
    const files = await start()

    answers[0](filesPart([projectFile({ id: 3 }), projectFile({ id: 2, name: 'old' })], '2'))
    await flushPromises()
    expect(files.loaded.value).toBe(false)
    expect(files.files.value).toEqual([])

    // A file that was read meanwhile may come again: the later one counts.
    answers[1](filesPart([projectFile({ id: 2, name: 'new' }), projectFile({ id: 1 })]))
    await flushPromises()
    expect(files.loaded.value).toBe(true)
    expect(files.files.value.map((f) => f.id)).toEqual([3, 2, 1])
    expect(files.files.value[1].name).toBe('new')
    expect(api.listSources.mock.calls).toEqual([
      ['p1', null],
      ['p1', '2'],
    ])
  })

  it('sorts the files of all parts together, the newest first', async () => {
    api.listSources
      .mockResolvedValueOnce(
        filesPart(
          [projectFile({ id: 5, createdAt: 40 }), projectFile({ id: 4, createdAt: 10 })],
          '4'
        )
      )
      .mockResolvedValueOnce(
        filesPart([projectFile({ id: 2, createdAt: 30 }), projectFile({ id: 1, createdAt: 10 })])
      )
    const files = await start()
    expect(files.files.value.map((f) => f.id)).toEqual([5, 2, 4, 1])
  })

  it('says so when a part of the first list fails, and keeps the list it has later', async () => {
    api.listSources
      .mockResolvedValueOnce(filesPart([projectFile({ id: 2 })], '2'))
      .mockRejectedValueOnce(new ApiError(500, ''))
    const files = await start()
    expect(files.loadFailed.value).toBe(true)

    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 2 }), projectFile({ id: 1 })]))
    await files.load()
    expect(files.loadFailed.value).toBe(false)

    api.listSources
      .mockResolvedValueOnce(filesPart([], '2'))
      .mockRejectedValueOnce(new ApiError(500, ''))
    await files.load()
    expect(files.loadFailed.value).toBe(false)
    expect(files.files.value.map((f) => f.id)).toEqual([2, 1])
  })

  it('loads again from the start after a list that failed, and says so when it fails again', async () => {
    api.listSources.mockRejectedValue(new ApiError(500, ''))
    const files = await start()
    expect(files.loadFailed.value).toBe(true)

    const again = files.load()
    expect(files.loadFailed.value).toBe(false)
    expect(files.loaded.value).toBe(false)
    await again
    expect(files.loadFailed.value).toBe(true)
    expect(files.loaded.value).toBe(true)
  })

  it('says that a file could not be deleted from another page too', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1 })]))
    let refuse: (reason: unknown) => void = () => undefined
    api.removeSource.mockImplementationOnce(() => new Promise((_done, no) => (refuse = no)))
    const project = ref('p1')
    const files = await start(project)
    const removed = files.remove([1])
    project.value = 'p2'
    await flushPromises()
    refuse(new ApiError(500, ''))

    expect(await removed).toBe(false)
    expect(error).toHaveBeenCalledWith('The file could not be deleted.')
  })

  it.each([
    [
      429,
      'rate_limited',
      'Your limit for reading files is used up. Move to a larger plan to have more files read.',
    ],
    [
      429,
      'budget_used_up',
      'Your usage budget is used up. Files can be read again as soon as there is budget.',
    ],
    [429, undefined, 'Your limit for reading files or your usage budget is used up.'],
    [
      409,
      'storage_full',
      'Your storage is full. Delete files or move to a larger plan for more space.',
    ],
    [422, undefined, 'The file could not be read again.'],
    [502, undefined, 'The file could not be read again.'],
  ])('says why a file was not read again: %i %s', async (status, code, sentence) => {
    api.refreshSource.mockRejectedValueOnce(new ApiError(status, 'A sentence of the server', code))
    const files = await start()
    await files.read(1)
    const aboutLimit = status === 429 || code === 'storage_full'
    expect(error.mock.calls).toEqual([aboutLimit ? [sentence, LIMIT_TOAST_MS] : [sentence]])
  })

  it('says when files can be read again, for one file and for all of them', async () => {
    const refusal = new ApiError(429, 'A sentence of the server', 'rate_limited', {
      resetAt: RESET_AT,
    })
    api.refreshSource.mockRejectedValueOnce(refusal)
    api.readSources.mockRejectedValueOnce(refusal)
    const files = await start()
    await files.read(1)
    await files.readAll()

    const sentence = expect.stringMatching(
      /^Your limit for reading files is used up for now\. Files can be read again from Jan 15, 2027, /
    )
    expect(error.mock.calls).toEqual([
      [sentence, LIMIT_TOAST_MS],
      [sentence, LIMIT_TOAST_MS],
    ])
  })

  it('ends an older load with the newest one, which alone goes on', async () => {
    const files = await start()
    api.listSources.mockClear()
    const answers: ((part: ProjectSourcesPart) => void)[] = []
    api.listSources.mockImplementation(() => new Promise((resolve) => answers.push(resolve)))
    const ended = vi.fn()
    void files.load().then(ended)
    void files.load().then(ended)

    answers[0](filesPart([projectFile({ id: 9 })], '9'))
    await flushPromises()
    expect(ended).not.toHaveBeenCalled()

    answers[1](filesPart([projectFile({ id: 1 })]))
    await flushPromises()
    expect(ended).toHaveBeenCalledTimes(2)
    expect(files.files.value.map((f) => f.id)).toEqual([1])
    expect(api.listSources).toHaveBeenCalledTimes(2)
  })

  it('asks for a list in three parts a third as often while a file is read', async () => {
    vi.useFakeTimers()
    try {
      api.listSources.mockImplementation(async (_id, after) => {
        if (after === null) return filesPart([projectFile({ id: 3, state: 'reading' })], '3')
        return after === '3'
          ? filesPart([projectFile({ id: 2 })], '2')
          : filesPart([projectFile({ id: 1 })])
      })
      await start()
      expect(api.listSources).toHaveBeenCalledTimes(3)

      await vi.advanceTimersByTimeAsync(5_900)
      expect(api.listSources).toHaveBeenCalledTimes(3)
      await vi.advanceTimersByTimeAsync(200)
      expect(api.listSources).toHaveBeenCalledTimes(6)
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps the rows that could not be deleted', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1 }), projectFile({ id: 2 })]))
    api.removeSource.mockResolvedValueOnce(undefined).mockRejectedValueOnce(new ApiError(500, ''))
    const files = await start()

    expect(await files.remove([1, 2])).toBe(false)
    expect(files.files.value.map((f) => f.id)).toEqual([2])
    expect(error).toHaveBeenCalledWith('The file could not be deleted.')
  })

  it('says of a file somebody else added that it could not be removed, and reads the list again', async () => {
    const addedBy = { id: 2, name: 'Ben Maler' }
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1, addedBy })]))
    api.removeSource.mockRejectedValueOnce(new ApiError(500, ''))
    const files = await start()
    const reads = api.listSources.mock.calls.length

    expect(await files.remove([1])).toBe(false)
    expect(error).toHaveBeenCalledWith('The file could not be removed.')
    expect(api.listSources).toHaveBeenCalledTimes(reads + 1)
  })

  it('says that a file is no longer in the project when somebody took it out meanwhile', async () => {
    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1 }), projectFile({ id: 2 })]))
    api.moveSource.mockRejectedValue(new ApiError(404, ''))
    api.removeSource.mockRejectedValue(new ApiError(404, ''))
    const files = await start()
    api.listSources.mockResolvedValue(filesPart([]))

    await files.move([1], 'Tax')
    expect(info).toHaveBeenLastCalledWith('The file is no longer in the project.')
    await flushPromises()
    expect(files.files.value).toEqual([])

    api.listSources.mockResolvedValue(filesPart([projectFile({ id: 1 }), projectFile({ id: 2 })]))
    await files.load()
    api.listSources.mockResolvedValue(filesPart([]))
    expect(await files.remove([1, 2])).toBe(true)
    expect(info).toHaveBeenLastCalledWith('2 files are no longer in the project.')
    expect(files.files.value).toEqual([])
    expect(error).not.toHaveBeenCalled()
  })
})
