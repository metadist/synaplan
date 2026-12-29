import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, defineComponent, nextTick, ref } from 'vue'
import ProjectCalendarDrop from '@/components/projects/ProjectCalendarDrop.vue'
import {
  useProjectCalendarFiles,
  type ProjectCalendarFiles,
} from '@/composables/useProjectCalendarFiles'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import type { BoardFiles, BoardItem } from '@/services/api/projectBoardApi'
import { boardItem, englishI18n, projectFile } from './fixtures'

const notifyError = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: notifyError, warning: vi.fn(), success: vi.fn() }),
}))

const ics = (name = 'dates.ics') => new File(['BEGIN:VCALENDAR'], name, { type: 'text/calendar' })
const drop = (...files: File[]) => ({ files, folders: 0 })
/** What the board says of the files it has yet to read. */
const yetToRead = (reading: number, waiting: number): BoardFiles => ({
  success: true,
  reading,
  waiting,
  waitsFor: waiting > 0 ? 'full' : null,
})

/** The Calendar tab's place for calendar files, over a list of files the test holds. */
function page(options: { on?: boolean; tab?: string; loaded?: boolean } = {}) {
  const list = ref<ProjectSourceItem[]>([projectFile({ id: 1, name: 'old.ics', calendar: 'read' })])
  const items = ref<BoardItem[]>([])
  const uploading = ref<{ done: number; total: number } | null>(null)
  const projectId = ref('p1')
  const tab = ref(options.tab ?? 'calendar')
  const left = ref<BoardFiles | null>(null)
  const upload = vi.fn(async (files: File[], added?: (files: ProjectSourceItem[]) => void) => {
    const sent = files.map((file, i) =>
      projectFile({ id: 10 + i, name: file.name, state: 'reading', calendar: null })
    )
    list.value = [...sent, ...list.value]
    added?.(sent)
  })
  const load = vi.fn(async () => undefined)
  const loadBoard = vi.fn(async () => undefined)
  let calendar!: ProjectCalendarFiles
  const Host = defineComponent({
    components: { ProjectCalendarDrop },
    setup() {
      calendar = useProjectCalendarFiles(
        projectId,
        { files: list, uploading, loaded: ref(options.loaded ?? true), upload, load } as never,
        { items, savesDates: computed(() => options.on ?? true), load: loadBoard } as never,
        tab,
        left
      )
      return { calendar }
    },
    template: '<ProjectCalendarDrop :calendar="calendar" />',
  })
  const w = mount(Host, { global: { plugins: [englishI18n()] } })
  const readAs = (outcome: ProjectSourceItem['calendar'], state: ProjectSourceItem['state']) => {
    list.value = list.value.map((file) =>
      file.id >= 10 ? { ...file, state, calendar: outcome } : file
    )
  }
  return { w, list, items, uploading, projectId, left, upload, load, loadBoard, readAs, calendar }
}

describe('calendar files on the Calendar tab', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    notifyError.mockClear()
  })
  afterEach(() => vi.useRealTimers())

  it('is absent where calendar files are off, and takes nothing', () => {
    const { w, calendar, upload } = page({ on: false })

    expect(w.find('[data-testid="section-project-calendar-files"]').exists()).toBe(false)
    expect(calendar.take(drop(ics()))).toBe(false)
    expect(upload).not.toHaveBeenCalled()
  })

  it('leaves everything that is not only calendar files on the Calendar tab to the Files tab', () => {
    expect(page().calendar.take(drop(ics(), new File([''], 'offer.pdf')))).toBe(false)
    expect(page().calendar.take(drop())).toBe(false)
    expect(page().calendar.take({ files: [ics()], folders: 1 })).toBe(false)
    expect(page({ tab: 'files' }).calendar.take(drop(ics()))).toBe(false)
  })

  it('adds the file, waits until it is read, and shows its dates', async () => {
    const { w, items, calendar, upload, load, loadBoard, readAs } = page()
    const date = boardItem({
      kind: 'date',
      state: 'proposed',
      sourceFile: { id: 10, name: 'dates.ics' },
    })
    loadBoard.mockImplementation(async () => {
      items.value = [date]
    })

    expect(calendar.take(drop(ics()))).toBe(true)
    await flushPromises()
    expect(upload).toHaveBeenCalledOnce()
    expect(w.get('[data-testid="text-project-calendar-files"]').text()).not.toBe('')
    expect(w.text()).not.toContain('old.ics')

    await vi.advanceTimersByTimeAsync(2000)
    expect(load).toHaveBeenCalledOnce()
    expect(loadBoard).not.toHaveBeenCalled()

    readAs('read', 'ready')
    await vi.advanceTimersByTimeAsync(2000)
    expect(loadBoard).toHaveBeenCalledOnce()
    expect(w.get('[data-testid="text-project-calendar-file-read"]').text()).toContain('dates.ics')

    await vi.advanceTimersByTimeAsync(10_000)
    expect(load).toHaveBeenCalledTimes(2)

    const line = '[data-testid="text-project-calendar-file-read"]'
    items.value = [
      {
        ...date,
        state: 'open',
        proposedChange: { state: 'dropped' },
        proposedChangeFile: { id: 10, name: 'dates.ics' },
      },
    ]
    await nextTick()
    expect(w.find(line).exists()).toBe(true)
    items.value = [{ ...date, state: 'open' }]
    await nextTick()
    expect(w.find(line).exists()).toBe(false)
    expect(w.get('[data-testid="text-project-calendar-file-done"]').text()).toBe('dates.ics: Read.')
  })

  it('says that a file is older than the date', async () => {
    const { w, calendar, list } = page()
    calendar.take(drop(ics()))
    list.value = list.value.map((file) =>
      file.id === 10 ? { ...file, state: 'ready', calendar: 'nothing', calendarOlder: true } : file
    )
    await flushPromises()

    expect(w.find('[data-testid="text-project-calendar-file-nothing"]').exists()).toBe(false)
    expect(w.get('[data-testid="text-project-calendar-file-older"]').text()).toBe(
      'dates.ics: Read. This file is older than the date in the project and was left out.'
    )
  })

  it.each(['nothing', 'unreadable', 'tooMany', 'full'] as const)(
    'says what came of a file: %s',
    async (outcome) => {
      const { w, calendar, readAs } = page()
      calendar.take(drop(ics()))
      readAs(outcome, 'ready')
      await flushPromises()

      const line = `[data-testid="text-project-calendar-file-${outcome}"]`
      expect(w.get(line).text()).toContain('dates.ics')
      await w.get('[data-testid="btn-project-calendar-file-close"]').trigger('click')
      expect(w.find(line).exists()).toBe(false)
    }
  )

  it('says what came of a file of a full project once the board has read it again', async () => {
    const { w, items, calendar, left, load, readAs } = page()
    calendar.take(drop(ics()))
    await flushPromises()
    readAs('full', 'ready')
    await vi.advanceTimersByTimeAsync(2000)
    expect(w.find('[data-testid="text-project-calendar-file-full"]').exists()).toBe(true)
    load.mockClear()

    // Nobody asks while the file only waits for room.
    await vi.advanceTimersByTimeAsync(600_000)
    expect(load).not.toHaveBeenCalled()

    left.value = yetToRead(0, 1)
    await nextTick()
    expect(load).toHaveBeenCalledOnce()
    expect(w.find('[data-testid="text-project-calendar-file-full"]').exists()).toBe(true)

    // Somebody made room: the board reads the file again.
    left.value = yetToRead(1, 0)
    await nextTick()
    load.mockImplementation(async () => {
      readAs('read', 'ready')
      items.value = [
        boardItem({ kind: 'date', state: 'proposed', sourceFile: { id: 10, name: 'dates.ics' } }),
      ]
    })
    left.value = yetToRead(0, 0)
    await flushPromises()

    expect(w.find('[data-testid="text-project-calendar-file-full"]').exists()).toBe(false)
    expect(w.get('[data-testid="text-project-calendar-file-read"]').text()).toContain('dates.ics')
    load.mockClear()

    // A file that is read is not asked for again.
    left.value = yetToRead(1, 0)
    await nextTick()
    expect(load).not.toHaveBeenCalled()
  })

  it('says that a file whose processing failed could not be read', async () => {
    const { w, calendar, readAs } = page()
    calendar.take(drop(ics()))
    await flushPromises()
    readAs(null, 'failed')
    await nextTick()

    expect(w.find('[data-testid="text-project-calendar-file-unreadable"]').exists()).toBe(true)
  })

  it('says that a file takes longer, asks less often, and shows its dates when it is read', async () => {
    const { w, calendar, load, loadBoard, readAs } = page()
    calendar.take(drop(ics()))
    await vi.advanceTimersByTimeAsync(92_000)

    expect(calendar.reading.value).toBe(false)
    expect(w.get('[data-testid="text-project-calendar-file-later"]').text()).toContain('dates.ics')
    expect(loadBoard).not.toHaveBeenCalled()

    // It asked last after 90 seconds. Then 15 seconds later, 30 after that, a minute after that: twice as long each time.
    const asked = load.mock.calls.length
    await vi.advanceTimersByTimeAsync(13_000)
    expect(load.mock.calls.length - asked).toBe(1)
    await vi.advanceTimersByTimeAsync(29_000)
    expect(load.mock.calls.length - asked).toBe(1)
    await vi.advanceTimersByTimeAsync(1000)
    expect(load.mock.calls.length - asked).toBe(2)

    readAs('nothing', 'ready')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(w.find('[data-testid="text-project-calendar-file-later"]').exists()).toBe(false)
    expect(w.find('[data-testid="text-project-calendar-file-nothing"]').exists()).toBe(true)
    expect(loadBoard).toHaveBeenCalledOnce()

    const done = load.mock.calls.length
    await vi.advanceTimersByTimeAsync(600_000)
    expect(load.mock.calls.length).toBe(done)
  })

  it('asks a file nobody reads every five minutes at most', async () => {
    const { calendar, load } = page()
    calendar.take(drop(ics()))
    await vi.advanceTimersByTimeAsync(3_600_000)
    const asked = load.mock.calls.length
    await vi.advanceTimersByTimeAsync(3_600_000)

    expect(load.mock.calls.length - asked).toBe(12)
  })

  it('reads the board for a file that is read while another one still waits', async () => {
    const { w, list, items, calendar, loadBoard } = page()
    calendar.take(drop(ics('first.ics'), ics('second.ics')))
    await flushPromises()
    loadBoard.mockImplementation(async () => {
      items.value = [
        boardItem({ kind: 'date', state: 'proposed', sourceFile: { id: 10, name: 'first.ics' } }),
      ]
    })
    list.value = list.value.map((file) =>
      file.id === 10 ? { ...file, state: 'ready', calendar: 'read' } : file
    )
    await vi.advanceTimersByTimeAsync(2000)

    expect(loadBoard).toHaveBeenCalledOnce()
    expect(w.get('[data-testid="text-project-calendar-file-read"]').text()).toContain('first.ics')
    expect(calendar.reading.value).toBe(true)
  })

  it('says nothing of a calendar file that came another way', async () => {
    const { w, list, calendar, readAs } = page()
    calendar.take(drop(ics()))
    await flushPromises()
    readAs('nothing', 'ready')
    list.value = [projectFile({ id: 5, name: 'invite.ics', calendar: 'unreadable' }), ...list.value]
    await vi.advanceTimersByTimeAsync(2000)

    expect(w.find('[data-testid="text-project-calendar-file-nothing"]').exists()).toBe(true)
    expect(w.text()).not.toContain('invite.ics')
  })

  it('stops asking when another project is opened', async () => {
    const second = page()
    second.calendar.take(drop(ics()))
    await flushPromises()
    second.projectId.value = 'p2'
    await nextTick()
    await vi.advanceTimersByTimeAsync(10_000)
    expect(second.load).not.toHaveBeenCalled()
    expect(second.calendar.lines.value).toEqual([])
  })

  it('waits for a file that is added while another one is still sent', async () => {
    const { w, uploading, upload, load, list, readAs, calendar } = page()
    // The upload joins the line: it returns at once and the file is sent later.
    let sent: (files: ProjectSourceItem[]) => void = () => undefined
    upload.mockImplementation(async (_files, added) => {
      sent = added ?? sent
    })
    uploading.value = { done: 0, total: 2 }
    calendar.take(drop(ics()))
    await vi.advanceTimersByTimeAsync(120_000)
    expect(load).not.toHaveBeenCalled()
    expect(calendar.reading.value).toBe(true)

    uploading.value = null
    const file = projectFile({ id: 10, name: 'dates.ics' })
    list.value = [...list.value, file]
    sent([file])
    readAs('nothing', 'ready')
    await vi.advanceTimersByTimeAsync(2_000)
    expect(calendar.reading.value).toBe(false)
    expect(w.find('[data-testid="text-project-calendar-file-nothing"]').exists()).toBe(true)
  })

  it('refuses a chosen file that is no calendar, and takes one before the list is there', async () => {
    const choose = async (w: ReturnType<typeof page>['w'], file: File) => {
      const input = w.get('[data-testid="input-project-calendar-file"]')
      Object.defineProperty(input.element, 'files', { configurable: true, value: [file] })
      await input.trigger('change')
    }
    const { w, upload } = page()
    await choose(w, new File([''], 'offer.pdf'))
    expect(notifyError).toHaveBeenCalledOnce()
    await choose(w, ics())
    expect(upload).toHaveBeenCalledOnce()

    const early = page({ loaded: false })
    await choose(early.w, ics())
    expect(notifyError).toHaveBeenCalledOnce()
    expect(early.upload).toHaveBeenCalledOnce()
  })

  it('asks a finger to choose a file, not to drop one', () => {
    const button = page().w.get('[data-testid="btn-project-calendar-file"]')
    const [pointer, finger] = button.findAll('span')

    expect(pointer.text()).toBe('Drop a calendar file here to add its dates')
    expect(pointer.classes()).toContain('[@media(pointer:coarse)]:hidden')
    expect(finger.text()).toBe('Choose a calendar file to add its dates')
    expect(finger.classes()).toEqual(['hidden', '[@media(pointer:coarse)]:inline'])
  })
})
