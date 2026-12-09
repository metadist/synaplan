import { describe, expect, it } from 'vitest'
import { topicIcon, topicTitle } from '@/utils/topicDisplay'

describe('topicTitle', () => {
  it('names a topic by its short description, not its key or origin', () => {
    expect(topicTitle({ topic: 'smoke-rag-2cc0c3e2', shortDescription: 'Smoke RAG topic' })).toBe(
      'Smoke RAG topic'
    )
  })

  it('falls back to the key when the topic has no description', () => {
    expect(topicTitle({ topic: 'general', shortDescription: '  ' })).toBe('general')
  })
})

describe('topicIcon', () => {
  it('gives a widget topic its own icon and an unknown topic the generic one', () => {
    expect(topicIcon('w_3f9a1c2b7d4e5f')).toBe('heroicons:rectangle-group')
    expect(topicIcon('custom-thing')).toBe('heroicons:sparkles')
  })
})
