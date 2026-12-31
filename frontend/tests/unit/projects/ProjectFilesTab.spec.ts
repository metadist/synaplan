import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import ProjectFilesTab from '@/components/projects/ProjectFilesTab.vue'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import type { ProjectItem, ProjectSourceItem } from '@/services/api/projectsApi'
import { englishI18n, projectFile } from './fixtures'

const removeMany = vi.hoisted(() => vi.fn())
const showToAll = vi.hoisted(() => vi.fn())

vi.mock('@/composables/useProjectFileActions', () => ({
  useProjectFileActions: () => ({
    download: vi.fn(),
    remove: vi.fn(),
    removeMany,
    showToAll,
    createWithAi: vi.fn(),
  }),
}))

vi.mock('@/services/api/httpClient', () => ({
  getApiBaseUrl: () => '',
}))

vi.mock('@/services/api/mediaAuth', () => ({
  useMediaSrc: () => ({ mediaSrc: (url: string) => url }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ prompt: vi.fn() }),
}))

const project = { id: 'p1', name: 'House' } as ProjectItem

function fakeFiles(list: ProjectSourceItem[], loaded = true): ProjectFiles {
  const files = ref(list)
  const dropWithoutFile = ref(false)
  return {
    files,
    loaded: ref(loaded),
    loadFailed: ref(false),
    busyIds: ref(new Set<number>()),
    uploading: ref(null),
    undone: ref(0),
    dropWithoutFile,
    dismissDropNotice: () => {
      dropWithoutFile.value = false
    },
    count: computed(() => files.value.length),
    load: vi.fn(),
    add: vi.fn(),
    upload: vi.fn().mockResolvedValue(undefined),
    move: vi.fn().mockResolvedValue(undefined),
    renameGroup: vi.fn().mockResolvedValue(true),
    read: vi.fn().mockResolvedValue(undefined),
    readAll: vi.fn().mockResolvedValue(undefined),
    remove: vi.fn().mockResolvedValue(true),
  } as unknown as ProjectFiles
}

function mountTab(files: ProjectFiles) {
  return mount(ProjectFilesTab, {
    props: { project, files },
    attachTo: document.body,
    global: {
      plugins: [englishI18n()],
      stubs: {
        Icon: true,
        teleport: true,
        ProjectFilePreview: true,
        AddSourceDialog: true,
        ProjectNewMenu: true,
      },
    },
  })
}

const find = (wrapper: ReturnType<typeof mountTab>, id: string) =>
  wrapper.find(`[data-testid="${id}"]`)

describe('ProjectFilesTab', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
  })

  it('says what to do when the project has no file yet', () => {
    const wrapper = mountTab(fakeFiles([]))
    expect(find(wrapper, 'text-project-files-empty').text()).toContain(
      'Drop files anywhere on this page, or press New. Every chat in this project can use them.'
    )
    expect(find(wrapper, 'btn-project-files-empty-upload').text()).toContain('Upload files')
    expect(find(wrapper, 'list-project-files').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows no empty state before the list has loaded', () => {
    const wrapper = mountTab(fakeFiles([], false))
    expect(find(wrapper, 'text-project-files-empty').exists()).toBe(false)
    wrapper.unmount()
  })

  it('puts the files under their groups with a count, "Other" last', () => {
    const wrapper = mountTab(
      fakeFiles([
        projectFile({ id: 1, name: 'a.pdf', group: null }),
        projectFile({ id: 2, name: 'b.pdf', group: 'Tax' }),
        projectFile({ id: 3, name: 'c.pdf', group: 'Bank' }),
        projectFile({ id: 4, name: 'd.pdf', group: 'Tax' }),
      ])
    )
    const sections = wrapper.findAll('[data-testid="section-project-file-group"]')
    expect(sections.map((s) => s.find('h2').text())).toEqual(['Bank · 1', 'Tax · 2', 'Other · 1'])
    expect(sections[1].findAll('[data-testid^="item-project-file-"]')).toHaveLength(2)
    // "Other" is not a group, so it has no name to change.
    expect(sections[0].find('[data-testid="btn-project-file-group-rename"]').exists()).toBe(true)
    expect(sections[2].find('[data-testid="btn-project-file-group-rename"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('starts a long group with its first rows, and folds the button for the rest with them', async () => {
    const wrapper = mountTab(
      fakeFiles(Array.from({ length: 120 }, (_, i) => projectFile({ id: i + 1 })))
    )
    const group = find(wrapper, 'section-project-file-group')
    const rows = () => group.findAll('[data-testid^="item-project-file-"]')
    expect(group.get('h2').text()).toBe('Other · 120')
    expect(rows()).toHaveLength(100)

    const list = group.get('ul')
    const fold = group.get(`[aria-controls="${list.attributes('id')}"]`)
    expect(list.find('[data-testid="btn-project-rows-all"]').exists()).toBe(true)
    await fold.trigger('click')
    expect(list.attributes('style')).toContain('display: none')
    await fold.trigger('click')

    await find(wrapper, 'btn-project-rows-all').trigger('click')
    expect(rows()).toHaveLength(120)
    wrapper.unmount()
  })

  it('keeps the rows a search matches and says when none does', async () => {
    const wrapper = mountTab(
      fakeFiles([
        projectFile({ id: 1, name: 'Offer.pdf', group: 'Kitchen' }),
        projectFile({ id: 2, name: 'Car.pdf' }),
      ])
    )
    await find(wrapper, 'input-project-files-search').setValue('offer')
    expect(wrapper.findAll('[data-testid^="item-project-file-"]')).toHaveLength(1)

    await find(wrapper, 'input-project-files-search').setValue('zzz')
    expect(find(wrapper, 'text-project-files-no-match').text()).toBe('No file matches your search.')
    wrapper.unmount()
  })

  it('says what to do after a drop that brought no file, and the sentence can be closed', async () => {
    const files = fakeFiles([])
    const wrapper = mountTab(files)
    expect(find(wrapper, 'text-project-files-no-file').exists()).toBe(false)

    files.dropWithoutFile.value = true
    await flushPromises()
    expect(find(wrapper, 'text-project-files-no-file').text()).toContain(
      'Your mail program did not hand over the mail. Drag it to the desktop first, then drop the file here.'
    )

    await find(wrapper, 'btn-project-files-no-file-close').trigger('click')
    expect(files.dropWithoutFile.value).toBe(false)
    wrapper.unmount()
  })

  it('offers to read all files that are not read yet', async () => {
    const files = fakeFiles([
      projectFile({ id: 1, state: 'unread' }),
      projectFile({ id: 2, state: 'unread' }),
    ])
    const wrapper = mountTab(files)
    expect(find(wrapper, 'text-project-files-unread').text()).toContain('2 files are not read yet.')
    await find(wrapper, 'btn-project-files-read-all').trigger('click')
    expect(files.readAll).toHaveBeenCalledTimes(1)

    await wrapper.findAll('[data-testid="btn-project-file-read"]')[0].trigger('click')
    expect(files.read).toHaveBeenCalledWith(1)
    wrapper.unmount()
  })

  it('shows how far an upload is', async () => {
    const files = fakeFiles([])
    const wrapper = mountTab(files)
    files.uploading.value = { done: 40, total: 150 }
    await flushPromises()
    expect(find(wrapper, 'text-project-files-uploading').text()).toContain('Uploading … 40 of 150')
    wrapper.unmount()
  })

  it('shows the upload instead of the empty state while the first files arrive', async () => {
    const files = fakeFiles([])
    const wrapper = mountTab(files)
    files.uploading.value = { done: 0, total: 20 }
    await flushPromises()
    expect(find(wrapper, 'text-project-files-uploading').text()).toContain('Uploading … 0 of 20')
    expect(find(wrapper, 'text-project-files-empty').exists()).toBe(false)
    expect(find(wrapper, 'text-project-files-no-match').exists()).toBe(false)

    files.uploading.value = null
    await flushPromises()
    expect(find(wrapper, 'text-project-files-empty').exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps the rows in place while the move menu of a file is open', async () => {
    const alpha = projectFile({ id: 1, name: 'alpha.pdf' })
    const files = fakeFiles([alpha])
    const wrapper = mountTab(files)
    const order = () =>
      wrapper
        .findAll('[data-testid^="item-project-file-"]')
        .map((row) => row.attributes('data-testid'))
    const list = find(wrapper, 'list-project-files')
    await list.trigger('pointerenter')
    await find(wrapper, 'btn-project-file-move').trigger('click')
    await flushPromises()
    // The open menu covers the page: the pointer is no longer on the list.
    await list.trigger('pointerleave')

    files.files.value = [projectFile({ id: 2, name: 'arrived.pdf' }), alpha]
    await flushPromises()
    expect(order()).toEqual(['item-project-file-1', 'item-project-file-2'])

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    ;(document.activeElement as HTMLElement).blur()
    await flushPromises()
    expect(order()).toEqual(['item-project-file-2', 'item-project-file-1'])
    wrapper.unmount()
  })

  it('dates an attachment by the mail it came with', () => {
    const wrapper = mountTab(
      fakeFiles([
        projectFile({
          id: 1,
          mail: {
            from: 'Dr. Weiss <weiss@example.org>',
            date: '2026-12-08 10:00 UTC',
            subject: 'Hi',
            leftOut: [],
          },
        }),
        projectFile({
          id: 2,
          origin: 'mail',
          parentId: 1,
          createdAt: Date.UTC(2026, 0, 15) / 1000,
        }),
      ])
    )
    const meta = find(wrapper, 'item-project-file-2').find('[data-testid="text-project-file-meta"]')
    expect(meta.text()).toContain('Dec 8')
    expect(meta.text()).toContain('from the mail of Dr. Weiss')
    wrapper.unmount()
  })

  it('hands the picked files to the upload', async () => {
    const files = fakeFiles([])
    const wrapper = mountTab(files)
    const input = find(wrapper, 'input-project-files-upload')
    const picked = [new File(['x'], 'a.pdf'), new File(['y'], 'b.pdf')]
    Object.defineProperty(input.element, 'files', { value: picked, configurable: true })
    await input.trigger('change')
    expect(files.upload).toHaveBeenCalledWith(picked)
    wrapper.unmount()
  })

  it('moves one file from its row menu', async () => {
    const files = fakeFiles([
      projectFile({ id: 1, group: 'Tax' }),
      projectFile({ id: 2, group: 'Bank' }),
    ])
    const wrapper = mountTab(files)
    await find(wrapper, 'item-project-file-1')
      .find('[data-testid="btn-project-file-move"]')
      .trigger('click')
    await flushPromises()

    const groups = wrapper.findAll('[data-testid="btn-project-file-move-group"]')
    expect(groups.map((g) => g.attributes('aria-checked'))).toEqual(['false', 'true'])
    await groups[0].trigger('click')
    expect(files.move).toHaveBeenCalledWith([1], 'Bank')
    wrapper.unmount()
  })

  it('moves several picked files at once and clears the selection', async () => {
    const files = fakeFiles([
      projectFile({ id: 1, group: null }),
      projectFile({ id: 2, group: null }),
      projectFile({ id: 3, group: 'Bank' }),
    ])
    const wrapper = mountTab(files)
    expect(find(wrapper, 'bar-project-files-selection').exists()).toBe(false)

    await find(wrapper, 'item-project-file-1').find('input[type="checkbox"]').setValue(true)
    await find(wrapper, 'item-project-file-2').find('input[type="checkbox"]').setValue(true)
    expect(find(wrapper, 'bar-project-files-selection').text()).toContain('2 selected')

    await find(wrapper, 'btn-project-files-move-selected').trigger('click')
    await flushPromises()
    await find(wrapper, 'btn-project-file-move-group').trigger('click')
    await flushPromises()

    expect(files.move).toHaveBeenCalledWith([1, 2], 'Bank')
    expect(find(wrapper, 'bar-project-files-selection').exists()).toBe(false)
    wrapper.unmount()
  })

  it('deletes the picked files from the selection bar', async () => {
    removeMany.mockResolvedValue(undefined)
    const files = fakeFiles([
      projectFile({ id: 1 }),
      projectFile({ id: 2 }),
      projectFile({ id: 3 }),
    ])
    const wrapper = mountTab(files)
    await find(wrapper, 'item-project-file-1').find('input[type="checkbox"]').setValue(true)
    await find(wrapper, 'item-project-file-3').find('input[type="checkbox"]').setValue(true)

    const button = find(wrapper, 'btn-project-files-remove-selected')
    expect(button.text()).toBe('Delete')
    await button.trigger('click')
    await flushPromises()

    expect(removeMany).toHaveBeenCalledWith([1, 3])
    wrapper.unmount()
  })

  it('lets the bar wait while a picked file is being deleted', async () => {
    const files = fakeFiles([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const wrapper = mountTab(files)
    await find(wrapper, 'item-project-file-1').find('input[type="checkbox"]').setValue(true)
    await find(wrapper, 'item-project-file-2').find('input[type="checkbox"]').setValue(true)
    const remove = () => find(wrapper, 'btn-project-files-remove-selected')
    const move = () => find(wrapper, 'btn-project-files-move-selected')
    expect(remove().attributes('disabled')).toBeUndefined()

    files.busyIds.value = new Set([2])
    await flushPromises()
    expect(remove().attributes('disabled')).toBeDefined()
    expect(move().attributes('disabled')).toBeDefined()

    files.busyIds.value = new Set()
    await flushPromises()
    expect(remove().attributes('disabled')).toBeUndefined()
    wrapper.unmount()
  })

  it('drops a file from the selection when it leaves the project', async () => {
    const files = fakeFiles([projectFile({ id: 1 }), projectFile({ id: 2 })])
    const wrapper = mountTab(files)
    await find(wrapper, 'item-project-file-1').find('input[type="checkbox"]').setValue(true)
    files.files.value = [projectFile({ id: 2 })]
    await flushPromises()
    expect(find(wrapper, 'bar-project-files-selection').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps the rows where they are while the pointer is on the list', async () => {
    const files = fakeFiles([
      projectFile({ id: 1, name: 'IMG_1.jpg' }),
      projectFile({ id: 2, name: 'IMG_2.jpg' }),
    ])
    const wrapper = mountTab(files)
    const headings = () =>
      wrapper.findAll('[data-testid="section-project-file-group"] h2').map((h) => h.text())
    const order = () =>
      wrapper
        .findAll('[data-testid^="item-project-file-"]')
        .map((row) => row.attributes('data-testid'))

    await find(wrapper, 'list-project-files').trigger('pointerenter')
    // The server sorted the first photo into a group above "Other".
    files.files.value = [
      projectFile({ id: 1, name: 'IMG_1.jpg', group: 'Photos' }),
      projectFile({ id: 2, name: 'IMG_2.jpg' }),
    ]
    await flushPromises()
    expect(headings()).toEqual(['Other · 2'])
    expect(order()).toEqual(['item-project-file-1', 'item-project-file-2'])

    await find(wrapper, 'list-project-files').trigger('pointerleave')
    expect(headings()).toEqual(['Photos · 1', 'Other · 1'])
    wrapper.unmount()
  })

  it('offers to read a list again that could not be loaded', async () => {
    const files = fakeFiles([])
    files.loadFailed.value = true
    const wrapper = mountTab(files)
    expect(wrapper.get('[role="alert"]').text()).toBe('The files could not be loaded.')

    await find(wrapper, 'btn-project-files-retry').trigger('click')
    expect(files.load).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('puts the rows back at once when a move is undone while the pointer is on the list', async () => {
    const files = fakeFiles([
      projectFile({ id: 1, group: 'Photos' }),
      projectFile({ id: 2, group: 'Photos' }),
    ])
    const wrapper = mountTab(files)
    const headings = () =>
      wrapper.findAll('[data-testid="section-project-file-group"] h2').map((h) => h.text())

    // The message with "Undo" lies over the list: once it is gone, the pointer is on the rows.
    await find(wrapper, 'list-project-files').trigger('pointerenter')
    files.files.value = [
      projectFile({ id: 1, group: null }),
      projectFile({ id: 2, group: 'Photos' }),
    ]
    files.undone.value++
    await flushPromises()

    expect(headings()).toEqual(['Photos · 1', 'Other · 1'])
    wrapper.unmount()
  })

  describe('in a shared project', () => {
    const MEMBER = { role: 'member', shared: true, canAddSources: true } as const
    const ben = { id: 2, name: 'Ben Maler' }
    const mine = projectFile({ id: 1, group: 'Tax', canManage: true, addedBy: null })
    const theirs = projectFile({ id: 2, group: 'Tax', canManage: false, addedBy: ben })

    function open(files: ProjectFiles, as: Partial<ProjectItem>) {
      return mount(ProjectFilesTab, {
        props: { project: { ...project, ...as }, files },
        attachTo: document.body,
        global: {
          plugins: [englishI18n()],
          stubs: { Icon: true, teleport: true, ProjectFilePreview: true, ProjectNewMenu: true },
        },
      })
    }
    const inRow = (wrapper: ReturnType<typeof open>, id: number, name: string) =>
      wrapper.find(`[data-testid="item-project-file-${id}"] [data-testid="${name}"]`)
    const MANAGED = [
      'input-project-file-select',
      'btn-project-file-move',
      'btn-project-file-remove',
    ]

    it('lets a member add files, and move, pick and remove only their own', () => {
      const wrapper = open(fakeFiles([mine, theirs]), MEMBER)
      expect(wrapper.find('project-new-menu-stub').exists()).toBe(true)
      expect(find(wrapper, 'text-project-files-shared').exists()).toBe(true)
      expect(find(wrapper, 'text-project-files-read-only').exists()).toBe(false)
      for (const name of MANAGED) {
        expect(inRow(wrapper, 1, name).exists(), name).toBe(true)
        expect(inRow(wrapper, 2, name).exists(), name).toBe(false)
      }
      expect(inRow(wrapper, 2, 'text-project-file-meta').text()).toContain('added by Ben Maler')
      wrapper.unmount()
    })

    it('renames a group only when every file in it is the person’s own', async () => {
      const files = fakeFiles([
        mine,
        theirs,
        projectFile({ id: 3, group: 'Bank', canManage: true }),
      ])
      const wrapper = open(files, MEMBER)
      const renames = () => wrapper.findAll('[data-testid="btn-project-file-group-rename"]').length
      expect(renames()).toBe(1)

      // A search that hides the file of somebody else changes nothing about that.
      files.files.value = [mine, { ...theirs, name: 'hidden.pdf' }]
      await flushPromises()
      expect(renames()).toBe(0)
      wrapper.unmount()
    })

    it('counts as unread only what the person may have read', () => {
      const unread = [
        { ...mine, state: 'unread' as const },
        { ...theirs, state: 'unread' as const },
      ]
      const wrapper = open(fakeFiles(unread), MEMBER)
      expect(find(wrapper, 'btn-project-files-read-all').exists()).toBe(false)
      expect(inRow(wrapper, 2, 'btn-project-file-read').exists()).toBe(false)
      wrapper.unmount()
    })

    it('lets the owner manage every file, and says that one of them only leaves the project', async () => {
      const wrapper = open(fakeFiles([mine, { ...theirs, canManage: true }]), {
        role: 'owner',
        shared: true,
        canAddSources: true,
      })
      expect(inRow(wrapper, 1, 'btn-project-file-remove').attributes('title')).toBe('Delete')
      expect(inRow(wrapper, 2, 'btn-project-file-remove').attributes('title')).toBe(
        'Remove from project'
      )
      await inRow(wrapper, 1, 'input-project-file-select').setValue(true)
      const button = () => find(wrapper, 'btn-project-files-remove-selected').text()
      expect(button()).toBe('Delete')
      await inRow(wrapper, 2, 'input-project-file-select').setValue(true)
      expect(button()).toBe('Remove from project')
      wrapper.unmount()
    })

    it('says which file only the person sees, and shows it to everyone', async () => {
      const hidden = { ...mine, visibility: 'private' as const }
      const wrapper = open(fakeFiles([hidden, theirs]), MEMBER)
      expect(inRow(wrapper, 1, 'text-project-only-you').exists()).toBe(true)
      expect(inRow(wrapper, 2, 'text-project-only-you').exists()).toBe(false)
      const show = inRow(wrapper, 1, 'btn-project-show-to-all')
      ;(show.element as HTMLElement).focus()
      showToAll.mockImplementationOnce(() =>
        wrapper.setProps({ files: fakeFiles([{ ...hidden, visibility: 'project' }, theirs]) })
      )
      await show.trigger('click')
      expect(showToAll).toHaveBeenCalledWith(1)
      await flushPromises()
      // Its button is gone: the keyboard goes on in the same row.
      expect(document.activeElement).toBe(inRow(wrapper, 1, 'btn-project-file-open').element)
      wrapper.unmount()

      const alone = open(fakeFiles([hidden]), { role: 'owner', shared: false })
      expect(find(alone, 'text-project-only-you').exists()).toBe(false)
      expect(find(alone, 'text-project-files-shared').exists()).toBe(false)
      alone.unmount()

      // Sharing was switched off for the whole installation after people were invited.
      const off = open(fakeFiles([hidden]), { role: 'owner', shared: true, sharing: false })
      expect(find(off, 'text-project-only-you').exists()).toBe(false)
      expect(find(off, 'text-project-files-shared').exists()).toBe(false)
      off.unmount()
    })
  })

  it('is there to read for a member of a server that lets members add nothing', () => {
    const wrapper = mount(ProjectFilesTab, {
      props: { project: { ...project, role: 'member' }, files: fakeFiles([projectFile()]) },
      global: { plugins: [englishI18n()], stubs: { Icon: true, teleport: true } },
    })
    expect(find(wrapper, 'text-project-files-read-only').exists()).toBe(true)
    for (const name of [
      'btn-project-files-new',
      'input-project-file-select',
      'btn-project-file-move',
      'btn-project-file-remove',
    ]) {
      expect(find(wrapper, name).exists()).toBe(false)
    }
  })
})
