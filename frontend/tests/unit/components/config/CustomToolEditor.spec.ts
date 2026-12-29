import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import CustomToolEditor from '@/components/config/CustomToolEditor.vue'
import type { CustomTool } from '@/services/api/customToolsApi'

const { mockCreate, mockUpdate, mockSuccess, mockError } = vi.hoisted(() => ({
  mockCreate: vi.fn(),
  mockUpdate: vi.fn(),
  mockSuccess: vi.fn(),
  mockError: vi.fn(),
}))

vi.mock('@/services/api/customToolsApi', () => ({
  customToolsApi: { create: mockCreate, update: mockUpdate },
  customToolFieldClass: '',
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: mockSuccess, error: mockError }),
}))

const stored = (body?: unknown): CustomTool => ({
  id: 7,
  name: 'find_notes',
  registryName: 'custom_find_notes',
  title: 'Find notes',
  type: 'http',
  sideEffect: 'write',
  spec: {
    method: 'POST',
    url: 'https://api.example.com/notes',
    ...(body === undefined ? {} : { body }),
  },
  enabled: true,
  created: 1780000000,
  updated: 1780000000,
})

/** A tool from the API or from a bundle: its request carries parts the editor has no fields for. */
const fromApi = (body?: unknown): CustomTool => {
  const tool = stored(body)
  return {
    ...tool,
    spec: {
      ...tool.spec,
      headers: { 'X-Mandant': 'acme', Accept: 'application/json' },
      query: { lang: 'de', page: '{{input.page}}' },
      response: { path: 'data.items', max_chars: 4000 },
    },
  }
}

const mountEditor = (tool: CustomTool | null) =>
  mount(CustomToolEditor, {
    props: { tool },
    global: { stubs: { CustomToolTryPanel: true } },
  })

const bodyField = (wrapper: ReturnType<typeof mountEditor>) =>
  wrapper.get<HTMLTextAreaElement>('[data-testid="custom-tool-body"]')

const save = async (wrapper: ReturnType<typeof mountEditor>) => {
  await wrapper.get('[data-testid="btn-custom-tool-save"]').trigger('click')
  await flushPromises()
}

describe('CustomToolEditor body', () => {
  beforeEach(() => {
    mockCreate.mockReset().mockResolvedValue({})
    mockUpdate.mockReset().mockResolvedValue({})
    mockSuccess.mockReset()
    mockError.mockReset()
  })

  it('starts empty for a new tool and sends no body when the field is left alone', async () => {
    const wrapper = mountEditor(null)

    expect(bodyField(wrapper).element.value).toBe('')
    expect(bodyField(wrapper).attributes('placeholder')).toBe('{}')

    await save(wrapper)

    expect(mockCreate).toHaveBeenCalledTimes(1)
    const payload = mockCreate.mock.calls[0][0]
    expect(payload.spec).toEqual({ method: 'GET', url: '' })
    expect('body' in payload.spec).toBe(false)
  })

  it.each([
    ['no body', undefined],
    ['an empty object', {}],
    ['an empty list, as tools saved before were stored', []],
    ['null', null],
  ])('shows an empty field for a tool with %s and saves it without a body', async (_, body) => {
    const wrapper = mountEditor(stored(body))

    expect(bodyField(wrapper).element.value).toBe('')

    await save(wrapper)

    expect(mockUpdate).toHaveBeenCalledTimes(1)
    const [id, payload] = mockUpdate.mock.calls[0]
    expect(id).toBe(7)
    expect('body' in payload.spec).toBe(false)
  })

  it('shows a stored object and sends it back with its empty objects', async () => {
    const body = { filter: {}, ids: [], note: { text: '{{input.text}}' } }
    const wrapper = mountEditor(stored(body))

    expect(JSON.parse(bodyField(wrapper).element.value)).toEqual(body)

    await save(wrapper)

    const payload = mockUpdate.mock.calls[0][1]
    expect(JSON.stringify(payload.spec.body)).toBe(
      '{"filter":{},"ids":[],"note":{"text":"{{input.text}}"}}'
    )
  })

  it('sends what was typed into the field', async () => {
    const wrapper = mountEditor(null)

    await bodyField(wrapper).setValue('{"title": "{{input.title}}", "meta": {}}')
    await save(wrapper)

    expect(mockCreate.mock.calls[0][0].spec.body).toEqual({ title: '{{input.title}}', meta: {} })
  })

  it('sends no body once the field is cleared', async () => {
    const wrapper = mountEditor(stored({ text: 'first' }))

    await bodyField(wrapper).setValue('   ')
    await save(wrapper)

    expect('body' in mockUpdate.mock.calls[0][1].spec).toBe(false)
  })

  it('keeps the headers, the query and the response mapping of a tool it saves unchanged', async () => {
    const tool = fromApi({ filter: {}, ids: [] })
    const wrapper = mountEditor(tool)

    await save(wrapper)

    expect(mockUpdate).toHaveBeenCalledTimes(1)
    const payload = mockUpdate.mock.calls[0][1]
    expect(payload.spec).toEqual(tool.spec)
    expect(JSON.stringify(payload.spec.body)).toBe('{"filter":{},"ids":[]}')
  })

  it('replaces only the method, the address and the body it shows', async () => {
    const tool = fromApi({ text: 'first' })
    const wrapper = mountEditor(tool)

    await wrapper.get('[data-testid="custom-tool-method"]').setValue('PUT')
    await wrapper
      .get('[data-testid="custom-tool-url"]')
      .setValue('https://api.example.com/v2/notes')
    await bodyField(wrapper).setValue('{"text": "second"}')
    await save(wrapper)

    expect(mockUpdate.mock.calls[0][1].spec).toEqual({
      ...tool.spec,
      method: 'PUT',
      url: 'https://api.example.com/v2/notes',
      body: { text: 'second' },
    })
  })

  it('removes only the body once the field is cleared', async () => {
    const tool = fromApi({ text: 'first' })
    const wrapper = mountEditor(tool)

    await bodyField(wrapper).setValue('')
    await save(wrapper)

    const spec = mockUpdate.mock.calls[0][1].spec
    expect('body' in spec).toBe(false)
    expect(spec).toEqual({
      method: 'POST',
      url: 'https://api.example.com/notes',
      headers: tool.spec.headers,
      query: tool.spec.query,
      response: tool.spec.response,
    })
  })

  it('sends only the method, the address and a filled body for a new tool', async () => {
    const wrapper = mountEditor(null)

    await wrapper.get('[data-testid="custom-tool-url"]').setValue('https://api.example.com/notes')
    await bodyField(wrapper).setValue('{"text": "{{input.text}}"}')
    await save(wrapper)

    expect(mockCreate.mock.calls[0][0].spec).toEqual({
      method: 'GET',
      url: 'https://api.example.com/notes',
      body: { text: '{{input.text}}' },
    })
  })

  it('does not save a body that is no JSON', async () => {
    const wrapper = mountEditor(null)

    await bodyField(wrapper).setValue('{"title": ')
    await save(wrapper)

    expect(mockCreate).not.toHaveBeenCalled()
  })
})
