import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'

import NewDocumentButton from '@/components/files/NewDocumentButton.vue'
import NewDocumentRow from '@/components/files/NewDocumentRow.vue'

/** What the configuration says about the office editor; it can change while the page is open. */
const editorIsSetUp = ref(true)

const { canEditInOffice, createOfficeDocument, push, sayRequest } = vi.hoisted(() => ({
  canEditInOffice: vi.fn(),
  createOfficeDocument: vi.fn(),
  push: vi.fn(),
  sayRequest: vi.fn(),
}))

vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('@/composables/useOfficeEditorFeature', () => ({ canEditInOffice }))
vi.mock('@/composables/useFileRefusal', () => ({ useFileRefusal: () => ({ sayRequest }) }))
vi.mock('@/services/api/officeDocumentsApi', () => ({ createOfficeDocument }))
vi.mock('@/services/filePreview', () => ({
  previewIconForName: (name: string) => `icon:${name}`,
}))

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  missingWarn: false,
  fallbackWarn: false,
  messages: {
    en: {
      common: { cancel: 'Cancel' },
      files: {
        newDocument: {
          action: 'New document',
          kindLabel: 'Kind of document',
          kind: { docx: 'Document', xlsx: 'Spreadsheet', pptx: 'Presentation' },
          nameLabel: 'Name of the new document',
          defaultName: {
            docx: 'Untitled document',
            xlsx: 'Untitled spreadsheet',
            pptx: 'Untitled presentation',
          },
          create: 'Create and open',
          hint: 'Saved in the target folder above.',
          failed: 'The document could not be created.',
        },
      },
    },
  },
})

const wrappers: VueWrapper[] = []
const global = { plugins: [i18n], stubs: { Icon: true, DocumentPlusIcon: true } }

canEditInOffice.mockImplementation(() => editorIsSetUp.value)

afterEach(() => {
  while (wrappers.length > 0) wrappers.pop()?.unmount()
  vi.clearAllMocks()
  editorIsSetUp.value = true
})

describe('NewDocumentButton', () => {
  const button = (open = false) => {
    const wrapper = mount(NewDocumentButton, { props: { open }, global })
    wrappers.push(wrapper)
    return wrapper
  }

  it('is absent where the office editor is not set up', () => {
    editorIsSetUp.value = false

    expect(button().find('[data-testid="btn-new-document"]').exists()).toBe(false)
  })

  it('follows the configuration while the page stays open', async () => {
    editorIsSetUp.value = false
    const wrapper = button()
    expect(wrapper.find('[data-testid="btn-new-document"]').exists()).toBe(false)

    editorIsSetUp.value = true
    await nextTick()
    expect(wrapper.find('[data-testid="btn-new-document"]').exists()).toBe(true)
    expect(wrapper.emitted('update:open')).toBeUndefined()
  })

  it('closes the row when the editor is switched off under it', async () => {
    const wrapper = button(true)

    editorIsSetUp.value = false
    await nextTick()

    expect(wrapper.find('[data-testid="btn-new-document"]').exists()).toBe(false)
    expect(wrapper.emitted('update:open')).toEqual([[false]])
  })

  it('opens and closes the row, and says which it is', async () => {
    const closed = button(false)
    const trigger = closed.get('[data-testid="btn-new-document"]')
    expect(trigger.text()).toBe('New document')
    expect(trigger.attributes('aria-expanded')).toBe('false')
    expect(trigger.attributes('aria-controls')).toBe('new-document-row')

    await trigger.trigger('click')
    expect(closed.emitted('update:open')).toEqual([[true]])

    const open = button(true)
    expect(open.get('[data-testid="btn-new-document"]').attributes('aria-expanded')).toBe('true')
    await open.get('[data-testid="btn-new-document"]').trigger('click')
    expect(open.emitted('update:open')).toEqual([[false]])
  })

  it('waits while files are uploaded', () => {
    const wrapper = mount(NewDocumentButton, { props: { open: false, disabled: true }, global })
    wrappers.push(wrapper)

    expect(wrapper.get('[data-testid="btn-new-document"]').attributes('disabled')).toBeDefined()
  })
})

describe('NewDocumentRow', () => {
  const row = (folder = '') => {
    const wrapper = mount(NewDocumentRow, { props: { folder }, global, attachTo: document.body })
    wrappers.push(wrapper)
    return wrapper
  }
  const kindOf = (wrapper: VueWrapper, kind: string) =>
    wrapper.get(`[data-testid="btn-new-document-kind-${kind}"]`)
  const nameOf = (wrapper: VueWrapper) => wrapper.get('[data-testid="input-new-document-name"]')
  const create = (wrapper: VueWrapper) =>
    wrapper.get('[data-testid="btn-new-document-create"]').trigger('click')

  it('starts with a text document and the cursor in the name', async () => {
    const wrapper = row()
    await flushPromises()

    expect(wrapper.attributes('id')).toBe('new-document-row')
    expect(kindOf(wrapper, 'docx').attributes('aria-checked')).toBe('true')
    expect(kindOf(wrapper, 'xlsx').attributes('aria-checked')).toBe('false')
    expect(nameOf(wrapper).attributes('placeholder')).toBe('Untitled document')
    expect(document.activeElement).toBe(nameOf(wrapper).element)
  })

  it('makes the document under the name the field shows, and opens it in the editor', async () => {
    createOfficeDocument.mockResolvedValue({ id: 812, filename: 'Untitled document.docx' })
    const wrapper = row('Contracts')

    await create(wrapper)
    await flushPromises()

    expect(createOfficeDocument).toHaveBeenCalledWith('docx', 'Untitled document', 'Contracts')
    expect(push).toHaveBeenCalledWith({ name: 'file-edit', params: { id: 812 } })
    expect(wrapper.emitted('close')).toHaveLength(1)
    expect(sayRequest).not.toHaveBeenCalled()
  })

  it('takes the chosen kind and the typed name', async () => {
    createOfficeDocument.mockResolvedValue({ id: 813, filename: 'Budget 2027.xlsx' })
    const wrapper = row()

    await kindOf(wrapper, 'xlsx').trigger('click')
    expect(nameOf(wrapper).attributes('placeholder')).toBe('Untitled spreadsheet')
    await nameOf(wrapper).setValue('  Budget 2027  ')
    await nameOf(wrapper).trigger('keyup.enter')
    await flushPromises()

    expect(createOfficeDocument).toHaveBeenCalledWith('xlsx', 'Budget 2027', '')
    expect(push).toHaveBeenCalledWith({ name: 'file-edit', params: { id: 813 } })
  })

  it('moves the choice with the arrow keys, around both ends', async () => {
    const wrapper = row()
    await flushPromises()

    await kindOf(wrapper, 'docx').trigger('keydown', { key: 'ArrowRight' })
    expect(kindOf(wrapper, 'xlsx').attributes('aria-checked')).toBe('true')
    expect(kindOf(wrapper, 'xlsx').attributes('tabindex')).toBe('0')
    expect(kindOf(wrapper, 'docx').attributes('tabindex')).toBe('-1')
    expect(document.activeElement).toBe(kindOf(wrapper, 'xlsx').element)

    await kindOf(wrapper, 'xlsx').trigger('keydown', { key: 'ArrowRight' })
    await kindOf(wrapper, 'pptx').trigger('keydown', { key: 'ArrowRight' })
    expect(kindOf(wrapper, 'docx').attributes('aria-checked')).toBe('true')

    await kindOf(wrapper, 'docx').trigger('keydown', { key: 'ArrowLeft' })
    expect(kindOf(wrapper, 'pptx').attributes('aria-checked')).toBe('true')
  })

  it('closes on Escape and on Cancel, without making anything', async () => {
    const wrapper = row()

    await nameOf(wrapper).trigger('keyup.esc')
    await wrapper.get('[data-testid="btn-new-document-cancel"]').trigger('click')

    expect(wrapper.emitted('close')).toHaveLength(2)
    expect(createOfficeDocument).not.toHaveBeenCalled()
  })

  it('says why a document was not made, and stays open', async () => {
    const refused = new Error('storage_full')
    createOfficeDocument.mockRejectedValue(refused)
    const wrapper = row()

    await nameOf(wrapper).setValue('Offer')
    await create(wrapper)
    await flushPromises()

    expect(sayRequest).toHaveBeenCalledWith(refused, 'files.newDocument.failed')
    expect(push).not.toHaveBeenCalled()
    expect(wrapper.emitted('close')).toBeUndefined()
    expect((nameOf(wrapper).element as HTMLInputElement).value).toBe('Offer')
    expect(
      wrapper.get('[data-testid="btn-new-document-create"]').attributes('disabled')
    ).toBeUndefined()
  })

  it('makes one document for two clicks', async () => {
    let finish: (file: { id: number }) => void = () => {}
    createOfficeDocument.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    const wrapper = row()

    await create(wrapper)
    expect(wrapper.get('[data-testid="btn-new-document-create"]').attributes('disabled')).toBe('')
    await nameOf(wrapper).trigger('keyup.enter')
    finish({ id: 814 })
    await flushPromises()

    expect(createOfficeDocument).toHaveBeenCalledTimes(1)
    expect(push).toHaveBeenCalledTimes(1)
  })

  it('tells the toolbar while it makes the document, and stays open until then', async () => {
    let finish: (file: { id: number }) => void = () => {}
    createOfficeDocument.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    const wrapper = row()

    await create(wrapper)
    expect(wrapper.emitted('update:busy')).toEqual([[true]])

    // The field is disabled by now; a key event that still arrives must not close the row.
    await nameOf(wrapper).trigger('keyup.esc')
    await wrapper.get('[data-testid="btn-new-document-cancel"]').trigger('click')
    expect(wrapper.emitted('close')).toBeUndefined()

    finish({ id: 815 })
    await flushPromises()

    expect(wrapper.emitted('update:busy')).toEqual([[true], [false]])
    expect(wrapper.emitted('close')).toHaveLength(1)
    expect(push).toHaveBeenCalledTimes(1)
  })

  it('takes nobody to the editor who has left the library meanwhile', async () => {
    let finish: (file: { id: number }) => void = () => {}
    createOfficeDocument.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    const onBusy = vi.fn()
    const wrapper = mount(NewDocumentRow, {
      props: { folder: '', 'onUpdate:busy': onBusy },
      global,
    })

    await create(wrapper)
    wrapper.unmount()
    finish({ id: 816 })
    await flushPromises()

    expect(push).not.toHaveBeenCalled()
    expect(sayRequest).not.toHaveBeenCalled()
    expect(onBusy.mock.calls).toEqual([[true], [false]])
  })
})
