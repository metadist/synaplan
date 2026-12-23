import { afterEach, describe, expect, it, vi } from 'vitest'

const root = () => document.documentElement.classList

async function loadTheme(stored: string) {
  localStorage.setItem('theme', stored)
  vi.resetModules()
  return import('@/composables/useTheme')
}

afterEach(() => {
  localStorage.removeItem('theme')
  root().remove('dark', 'theme-oled')
})

describe('useTheme while printing', () => {
  it('renders the light palette from beforeprint to afterprint', async () => {
    const { useTheme } = await loadTheme('oled')
    const { isDark, isOled, theme } = useTheme()
    expect(root().contains('dark')).toBe(true)
    expect(root().contains('theme-oled')).toBe(true)

    window.dispatchEvent(new Event('beforeprint'))
    expect(isDark.value).toBe(false)
    expect(isOled.value).toBe(false)
    expect(root().contains('dark')).toBe(false)
    expect(root().contains('theme-oled')).toBe(false)

    window.dispatchEvent(new Event('afterprint'))
    expect(isDark.value).toBe(true)
    expect(root().contains('dark')).toBe(true)
    expect(root().contains('theme-oled')).toBe(true)
    expect(theme.value).toBe('oled')
    expect(localStorage.getItem('theme')).toBe('oled')
  })

  it('switches at once when the chat asks for the print palette', async () => {
    const { setPrintTheme, useTheme } = await loadTheme('dark')
    const { isDark } = useTheme()

    setPrintTheme(true)
    expect(isDark.value).toBe(false)
    expect(root().contains('dark')).toBe(false)

    setPrintTheme(false)
    expect(isDark.value).toBe(true)
    expect(root().contains('dark')).toBe(true)
  })
})
