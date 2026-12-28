import { describe, expect, it } from 'vitest'
import { usePasswordValidation } from '@/composables/usePasswordValidation'
import { i18n, supportedLanguages } from '@/i18n'

describe('usePasswordValidation', () => {
  it('names every rule a password breaks', () => {
    expect(usePasswordValidation('').errors).toEqual([
      'auth.passwordRules.minLength',
      'auth.passwordRules.uppercase',
      'auth.passwordRules.lowercase',
      'auth.passwordRules.number',
    ])
    expect(usePasswordValidation('longenough1').errors).toEqual(['auth.passwordRules.uppercase'])
    expect(usePasswordValidation('Correct1horse')).toMatchObject({ isValid: true, errors: [] })
  })

  it.each(supportedLanguages)('has a sentence for every rule in %s', (locale) => {
    const missing = usePasswordValidation('').errors.filter((key) => !i18n.global.te(key, locale))

    expect(missing).toEqual([])
  })
})
