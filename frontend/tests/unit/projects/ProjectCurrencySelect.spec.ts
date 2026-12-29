import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectCurrencySelect from '@/components/projects/ProjectCurrencySelect.vue'
import { projectsApi } from '@/services/api/projectsApi'
import { useProjectsStore } from '@/stores/projects'
import { OTHER_CURRENCIES, PROJECT_CURRENCIES, currencyOptions } from '@/utils/projectCurrencies'
import { englishI18n, projectItem } from './fixtures'

const failed = vi.fn()

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: failed, success: vi.fn() }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isAuthenticated: true, user: { id: 7 } }),
}))

const SELECT = '[data-testid="select-project-currency"]'

function mountSelect(currency = 'EUR') {
  const project = projectItem({ currency })
  useProjectsStore().projects = [project]
  return mount(ProjectCurrencySelect, {
    props: { projectId: project.id, currency },
    global: { plugins: [englishI18n()] },
  })
}

describe('the currency of a project’s costs', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.restoreAllMocks()
    failed.mockReset()
  })

  it('shows the currency the costs read in, with its name, and says what it is for', () => {
    const select = mountSelect('CHF').get<HTMLSelectElement>(SELECT)

    expect(select.element.value).toBe('CHF')
    expect(select.attributes('aria-label')).toBe('Currency of the costs')
    expect(select.get('option[value="CHF"]').text()).toBe('CHF – Swiss Franc')
  })

  it('offers every currency the server takes, the most used ones first', () => {
    const groups = mountSelect('EUR').get(SELECT).findAll('optgroup')

    expect(groups.map((group) => group.attributes('label'))).toEqual(['Often used', 'All others'])
    expect(groups[0].findAll('option')).toHaveLength(PROJECT_CURRENCIES.length)
    expect(groups[1].findAll('option')).toHaveLength(OTHER_CURRENCIES.length)
    expect(groups[0].find('option').attributes('value')).toBe('EUR')
  })

  it('still offers a currency the project got from a cost after the person picked another', async () => {
    const w = mountSelect('ISK')
    expect(w.get<HTMLSelectElement>(SELECT).element.value).toBe('ISK')

    await w.setProps({ currency: 'USD' })

    expect(w.get(SELECT).find('option[value="ISK"]').exists()).toBe(true)
    expect(w.get<HTMLSelectElement>(SELECT).element.value).toBe('USD')
  })

  it('keeps a currency that neither list knows as one more choice', () => {
    const select = mountSelect('QQQ').get<HTMLSelectElement>(SELECT)

    expect(select.element.value).toBe('QQQ')
    expect(select.findAll('option')).toHaveLength(
      PROJECT_CURRENCIES.length + OTHER_CURRENCIES.length + 1
    )
  })

  it('saves another currency on the project, and the earlier one again takes it back', async () => {
    const update = vi
      .spyOn(projectsApi, 'update')
      .mockImplementation(async (id, patch) => projectItem({ id, currency: patch.currency }))
    const w = mountSelect('EUR')

    await w.get(SELECT).setValue('USD')
    await flushPromises()

    expect(update).toHaveBeenCalledWith(projectItem().id, { currency: 'USD' })
    expect(useProjectsStore().projects[0].currency).toBe('USD')

    await w.setProps({ currency: 'USD' })
    await w.get(SELECT).setValue('EUR')
    await flushPromises()

    expect(update).toHaveBeenLastCalledWith(projectItem().id, { currency: 'EUR' })
    expect(failed).not.toHaveBeenCalled()
  })

  it('says so and shows the earlier currency again when the change did not happen', async () => {
    vi.spyOn(projectsApi, 'update').mockRejectedValue(new Error('offline'))
    const w = mountSelect('EUR')

    await w.get(SELECT).setValue('USD')
    await flushPromises()

    expect(failed).toHaveBeenCalledWith('The currency could not be changed. Please try again.')
    expect(w.get<HTMLSelectElement>(SELECT).element.value).toBe('EUR')
    expect(w.get(SELECT).attributes('disabled')).toBeUndefined()
  })

  it('names each currency in the language of the person, and a code nobody knows by itself', () => {
    const german = currencyOptions('EUR', 'de')
    expect(german.common.find((option) => option.code === 'CHF')?.label).toBe(
      'CHF – Schweizer Franken'
    )
    expect(german.others.find((option) => option.code === 'ISK')?.label).toBe(
      'ISK – Isländische Krone'
    )
    expect(currencyOptions('QQQ', 'en').others.at(-1)).toEqual({ code: 'QQQ', label: 'QQQ' })
    expect(currencyOptions(null, 'en').others).toHaveLength(OTHER_CURRENCIES.length)
  })
})
