import { describe, expect, it } from 'vitest'
import { nextTick, ref } from 'vue'
import { useEmailCheck, usePasswordValidation } from '@/composables/usePasswordValidation'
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

describe('useEmailCheck', () => {
  it('takes the error back as soon as the address is typed right, and sets none while typing', async () => {
    const email = ref('abc')
    const { emailInvalid, checkEmail } = useEmailCheck(email)
    expect(emailInvalid.value).toBe(false)

    expect(checkEmail()).toBe(false)
    email.value = 'abc@example'
    await nextTick()
    expect(emailInvalid.value).toBe(true)

    email.value = 'abc@example.com'
    await nextTick()
    expect(emailInvalid.value).toBe(false)

    email.value = 'abc@'
    await nextTick()
    expect(emailInvalid.value).toBe(false)
  })
})
