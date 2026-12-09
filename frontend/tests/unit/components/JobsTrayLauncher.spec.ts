import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import JobsTrayLauncher from '@/components/jobs/JobsTrayLauncher.vue'
import { useMediaJobsStore } from '@/stores/mediaJobs'
import { liveCallActive } from '@/services/liveVoice/callState'

const i18n = createI18n({ legacy: false, locale: 'en', missingWarn: false, fallbackWarn: false })

function mountLauncher() {
  return mount(JobsTrayLauncher, {
    global: {
      plugins: [i18n],
      stubs: { Teleport: true, JobsTray: true, Icon: true },
    },
  })
}

describe('JobsTrayLauncher', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    const store = useMediaJobsStore()
    store.activeJobs = [{ jobId: 'job-1', type: 'image', state: 'running' }]
  })

  afterEach(() => {
    liveCallActive.value = false
  })

  it('shows the pill while a render runs', () => {
    const wrapper = mountLauncher()

    expect(wrapper.find('[data-testid="jobs-tray-launcher"]').exists()).toBe(true)
  })

  it('hides the pill during a live conversation and brings it back after', async () => {
    liveCallActive.value = true
    const wrapper = mountLauncher()

    expect(wrapper.find('[data-testid="jobs-tray-launcher"]').exists()).toBe(false)

    liveCallActive.value = false
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-testid="jobs-tray-launcher"]').exists()).toBe(true)
  })
})
