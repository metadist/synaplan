import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import PartnerSignInButtons from '@/components/auth/PartnerSignInButtons.vue'

const alpha = { id: 'partner/alpha', name: 'Alpha School', enabled: true, icon: 'key' }
const beta = { id: 'partner/beta', name: 'Beta College', enabled: true, icon: 'key' }

describe('PartnerSignInButtons', () => {
  it('shows nothing when no partner is listed', () => {
    const wrapper = mount(PartnerSignInButtons, { props: { partners: [] } })

    expect(wrapper.find('[data-testid="section-partner-sign-in"]').exists()).toBe(false)
  })

  it('shows one button per partner, named as the partner is', () => {
    const wrapper = mount(PartnerSignInButtons, { props: { partners: [alpha, beta] } })

    expect(wrapper.get('[data-testid="section-partner-sign-in"] p').text()).toBe(
      'Or sign in through your organisation'
    )
    expect(wrapper.get('[data-testid="btn-social-partner/alpha"]').text()).toBe('Alpha School')
    expect(wrapper.get('[data-testid="btn-social-partner/beta"]').text()).toBe('Beta College')
  })

  it('hands the clicked partner to the page', async () => {
    const wrapper = mount(PartnerSignInButtons, { props: { partners: [alpha, beta] } })

    await wrapper.get('[data-testid="btn-social-partner/beta"]').trigger('click')

    expect(wrapper.emitted('select')).toEqual([['partner/beta']])
  })
})
