import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'

export interface PasswordValidation {
  isValid: boolean
  /** The rules the password breaks, as i18n keys. */
  errors: string[]
  strength: 'weak' | 'medium' | 'strong'
}

export function usePasswordValidation(password: string): PasswordValidation {
  const errors: string[] = []

  // Min length
  if (password.length < 8) {
    errors.push('auth.passwordRules.minLength')
  }

  // Uppercase
  if (!/[A-Z]/.test(password)) {
    errors.push('auth.passwordRules.uppercase')
  }

  // Lowercase
  if (!/[a-z]/.test(password)) {
    errors.push('auth.passwordRules.lowercase')
  }

  // Number
  if (!/\d/.test(password)) {
    errors.push('auth.passwordRules.number')
  }

  // Calculate strength
  let strength: 'weak' | 'medium' | 'strong' = 'weak'
  if (errors.length === 0) {
    if (password.length >= 12 && /[!@#$%^&*(),.?":{}|<>]/.test(password)) {
      strength = 'strong'
    } else if (password.length >= 10) {
      strength = 'medium'
    }
  }

  return {
    isValid: errors.length === 0,
    errors,
    strength,
  }
}

/**
 * The rules a password field shows as broken: none until a save was refused
 * for them, then always those of the password as it stands.
 */
export function usePasswordErrors(password: Ref<string>): {
  passwordErrors: ComputedRef<string[]>
  checkPassword: () => boolean
} {
  const refused = ref(false)
  const passwordErrors = computed(() =>
    refused.value ? usePasswordValidation(password.value).errors : []
  )
  const checkPassword = (): boolean => {
    refused.value = !usePasswordValidation(password.value).isValid
    return !refused.value
  }
  return { passwordErrors, checkPassword }
}

/** An address is checked when the field is left or sent, and right again as soon as it is typed right. */
export function useEmailCheck(email: Ref<string>): {
  emailInvalid: Ref<boolean>
  checkEmail: () => boolean
} {
  const emailInvalid = ref(false)
  const checkEmail = (): boolean => {
    emailInvalid.value = !validateEmail(email.value)
    return !emailInvalid.value
  }
  watch(email, (address) => {
    if (address === '' || validateEmail(address)) emailInvalid.value = false
  })
  return { emailInvalid, checkEmail }
}

export function validateEmail(email: string): boolean {
  const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
  return emailRegex.test(email)
}
