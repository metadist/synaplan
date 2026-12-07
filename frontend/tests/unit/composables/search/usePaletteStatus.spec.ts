import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { usePaletteStatus } from '@/composables/search/usePaletteStatus'
import type { RemoteStatus } from '@/composables/search/useRemoteSearch'
import type { AiStatus } from '@/composables/search/useSearchInterpret'
import { parseScope } from '@/composables/search/useSmartSearch'

function statusFor(query: string, remoteStatus: RemoteStatus = 'idle', hasMatches = false) {
  let text = ''
  mount(
    defineComponent({
      setup() {
        const { statusText } = usePaletteStatus({
          parsed: ref(parseScope(query)),
          hasMatches: ref(hasMatches),
          remoteStatus: ref(remoteStatus),
          semanticAvailable: ref(true),
          indexing: ref(false),
          aiStatus: ref<AiStatus>('idle'),
          aiOutcome: ref(null),
        })
        text = statusText.value
        return () => h('div')
      },
    })
  )
  return text
}

describe('usePaletteStatus', () => {
  it('says what a bare prefix searches', () => {
    expect(statusFor('>')).toContain('action')
    expect(statusFor('#')).toContain('setting')
    expect(statusFor('@')).toContain('file name')
    expect(statusFor('')).toContain('Type what you are looking for')
  })

  it('asks for a second character instead of claiming nothing matches', () => {
    expect(statusFor('@a')).toBe('Type at least 2 characters to search.')
    expect(statusFor('#a')).toBe('Type at least 2 characters to search.')
    expect(statusFor('x')).toBe('Type at least 2 characters to search.')
  })

  it('says nothing matches once the server was asked, or for local-only commands', () => {
    expect(statusFor('@ab', 'ready')).toContain('Nothing matches “ab”')
    expect(statusFor('>q')).toContain('Nothing matches “q”')
  })

  it('stays quiet while there are matches', () => {
    expect(statusFor('@a', 'idle', true)).toBe('')
  })
})
