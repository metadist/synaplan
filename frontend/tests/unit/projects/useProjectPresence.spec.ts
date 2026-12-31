import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref } from 'vue'

vi.mock('@/services/api/projectsApi', () => ({ projectsApi: {} }))
vi.mock('@/services/api/iamApi', () => ({ iamApi: {} }))

import { useProjectPresence, type ProjectPresence } from '@/composables/useProjectPresence'
import { useProjectsStore } from '@/stores/projects'

function openPage(id: string) {
  const projectId = ref(id)
  let presence!: ProjectPresence
  const Page = defineComponent({
    setup() {
      const root = ref<HTMLElement | null>(null)
      presence = useProjectPresence(projectId, root)
      return () => h('div', { ref: root }, [h('textarea', { value: 'Tiles for Monday' })])
    },
  })
  const wrapper = mount(Page)
  return { projectId, presence, wrapper }
}

beforeEach(() => setActivePinia(createPinia()))

describe('what stood typed on the page of a project that was lost', () => {
  it('is kept', async () => {
    const { presence } = openPage('anas')
    useProjectsStore().lost = { anas: 'Kitchen' }
    await nextTick()
    expect(presence.lostName.value).toBe('Kitchen')
    expect(presence.typed.value).toEqual(['Tiles for Monday'])
  })

  it('is not the text of the project the person comes from', async () => {
    useProjectsStore().lost = { anas: 'Kitchen' }
    const { projectId, presence } = openPage('own')
    projectId.value = 'anas'
    await nextTick()
    expect(presence.lostName.value).toBe('Kitchen')
    expect(presence.typed.value).toEqual([])
  })
})
