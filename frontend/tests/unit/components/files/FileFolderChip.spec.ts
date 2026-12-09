import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'

import FileFolderChip from '@/components/files/FileFolderChip.vue'

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  messages: { en: { common: { folder: 'Folder' } } },
})

function mountChip(groupKey: string, label?: string | null) {
  return mount(FileFolderChip, {
    props: { groupKey, label },
    global: { plugins: [i18n], stubs: { Icon: true } },
  })
}

describe('FileFolderChip', () => {
  it("names a widget's knowledge after the widget and keeps the key out of sight", () => {
    const chip = mountChip('TASKPROMPT:w_3f9a1c2b7d4e5f', 'Support widget')

    expect(chip.text()).toBe('Support widget')
    expect(chip.attributes('title')).toBe('Support widget')
    expect(chip.html()).not.toContain('TASKPROMPT')
  })

  it('says "Folder" for a machine key whose owner is gone', () => {
    const chip = mountChip('TASKPROMPT:deleted-topic', null)

    expect(chip.text()).toBe('Folder')
    expect(chip.html()).not.toContain('TASKPROMPT')
  })

  it('opens the folder by its key', async () => {
    const chip = mountChip('Contracts', 'Contracts')

    await chip.trigger('click')

    expect(chip.emitted('open')).toEqual([['Contracts']])
  })
})
