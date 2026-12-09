import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'

vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/services/api/nativeHaptics', () => ({ triggerHapticImpact: vi.fn() }))
vi.mock('@/composables/useIamFeature', () => ({ isIamSharingEnabled: () => true }))
vi.mock('@/services/api/iamApi', () => ({
  iamApi: {
    listSharedWithMe: vi.fn(async () => [
      {
        id: '9:TASKPROMPT:help',
        name: 'TASKPROMPT:help',
        meta: { fileCount: 2, ownerId: 9, label: 'Help desk' },
      },
    ]),
  },
}))

import KnowledgeFolderPicker from '@/components/KnowledgeFolderPicker.vue'

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  messages: {
    en: {
      common: { folder: 'Folder' },
      iam: { sharedFolder: 'Shared: {name}' },
      chatInput: {
        knowledgeGroup: 'Knowledge folder',
        knowledgeGroupNone: 'None',
        manageKnowledgeGroups: 'Manage folders',
      },
    },
  },
})

describe('KnowledgeFolderPicker', () => {
  it('names folders, keeps keys out of sight and names a shared folder after its owner', async () => {
    const picker = mount(KnowledgeFolderPicker, {
      props: {
        modelValue: '',
        groups: [
          { name: 'TASKPROMPT:help', label: 'Front desk', count: 1 },
          { name: 'Contracts', label: 'Contracts', count: 3 },
          { name: 'TASKPROMPT:gone', label: null, count: 1 },
        ],
      },
      global: { plugins: [i18n], stubs: { Icon: true } },
      attachTo: document.body,
    })
    await flushPromises()

    await picker.get('[data-testid="btn-knowledge-folder"]').trigger('click')

    const own = picker.findAll('[data-testid="opt-knowledge-folder"]').map((row) => row.text())
    const shared = picker.get('[data-testid="opt-knowledge-folder-shared"]').text()
    expect(own.map((text) => text.replace(/\d+$/, '').trim())).toEqual([
      'Front desk',
      'Contracts',
      'Folder',
    ])
    expect(shared).toBe('Shared: Help desk')
    expect(picker.html()).not.toContain('TASKPROMPT:')
    picker.unmount()
  })
})
