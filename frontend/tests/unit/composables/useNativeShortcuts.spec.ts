import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, ref, type Ref } from 'vue'
import { useNativeShortcuts, type ShortcutComposer } from '@/composables/useNativeShortcuts'
import type { ShortcutActionName } from '@/services/api/nativeShortcuts'

let push: ((p: { action: ShortcutActionName; token: string }) => void) | null = null
const stopListen = vi.fn()
const pending = { value: null as { action: ShortcutActionName; token: string } | null }
const native = { app: true, camera: true }
const photo = new File(['x'], 'photo.jpg')
const toastError = vi.fn()

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: toastError }),
}))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => native.app }))
vi.mock('@/services/api/nativeCamera', () => ({
  isNativeCameraAvailable: () => native.camera,
  captureNativePhoto: vi.fn(async () => photo),
}))
vi.mock('@/services/api/nativeShortcuts', () => ({
  onShortcutAction: (fn: typeof push) => {
    push = fn
    return stopListen
  },
  consumePendingShortcut: async () => pending.value,
}))

function composerStub(): ShortcutComposer {
  return { startDictation: vi.fn(async () => true), uploadFiles: vi.fn(async () => {}) }
}

function setup(composer: Ref<ShortcutComposer | null>, guest = false) {
  const gate = vi.fn()
  const wrapper = mount(
    defineComponent({
      setup() {
        useNativeShortcuts(composer, { active: () => guest, gate })
        return () => null
      },
    })
  )
  return { gate, wrapper }
}

describe('useNativeShortcuts', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    push = null
    pending.value = null
    native.app = true
    native.camera = true
  })

  it('runs a pushed shortcut once per token', async () => {
    const input = composerStub()
    setup(ref<ShortcutComposer | null>(input))
    push?.({ action: 'dictate', token: 't1' })
    await flushPromises()
    push?.({ action: 'dictate', token: 't1' })
    await flushPromises()
    expect(input.startDictation).toHaveBeenCalledTimes(1)
  })

  it('parks the cold-start shortcut until the composer exists', async () => {
    pending.value = { action: 'photo', token: 't2' }
    const composer = ref<ShortcutComposer | null>(null)
    setup(composer)
    await flushPromises()
    const input = composerStub()
    composer.value = input
    await flushPromises()
    expect(input.uploadFiles).toHaveBeenCalledWith([photo])
  })

  it('gates the camera for a guest', async () => {
    const input = composerStub()
    const { gate } = setup(ref<ShortcutComposer | null>(input), true)
    push?.({ action: 'photo', token: 't3' })
    await flushPromises()
    expect(gate).toHaveBeenCalledWith('attach')
    expect(input.uploadFiles).not.toHaveBeenCalled()
  })

  it('says so when there is no camera', async () => {
    native.camera = false
    setup(ref<ShortcutComposer | null>(composerStub()))
    push?.({ action: 'photo', token: 't4' })
    await flushPromises()
    expect(toastError).toHaveBeenCalledWith('chatInput.cameraUnavailable')
  })

  it('listens only in the native app and stops on unmount', () => {
    const { wrapper } = setup(ref<ShortcutComposer | null>(composerStub()))
    wrapper.unmount()
    expect(stopListen).toHaveBeenCalled()
    native.app = false
    push = null
    setup(ref<ShortcutComposer | null>(composerStub()))
    expect(push).toBeNull()
  })
})
