import { describe, expect, it } from 'vitest'
import type { Message, Part } from '@/stores/history'
import { liveStageMedia } from '@/utils/liveStageMedia'

const message = (id: string, role: Message['role'], parts: Part[]): Message =>
  ({ id, role, parts, timestamp: new Date(0) }) as Message

const question = (id: string): Message => message(id, 'user', [{ type: 'text', content: 'q' }])
const image = (url: string): Part => ({ type: 'image', url })

describe('liveStageMedia', () => {
  it('leaves out a picture the chat held before the conversation', () => {
    const messages = [question('u1'), message('a1', 'assistant', [image('/old.png')])]

    expect(liveStageMedia(messages, new Set(['u1', 'a1']))).toEqual([])
  })

  it('shows every picture and video of one question, in order', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png'), image('/two.png')]),
      message('a2', 'assistant', [{ type: 'video', url: '/clip.mp4', poster: '/clip.jpg' }]),
    ]

    const shown = liveStageMedia(messages, new Set())

    expect(shown.map((item) => item.url)).toEqual(['/one.png', '/two.png', '/clip.mp4'])
    expect(shown[2]).toMatchObject({ type: 'video', poster: '/clip.jpg' })
    expect(new Set(shown.map((item) => item.id)).size).toBe(3)
  })

  it('keeps the old pictures while the user talks on', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png')]),
      question('u2'),
      message('a2', 'assistant', [{ type: 'text', content: 'Sure.' }]),
    ]

    expect(liveStageMedia(messages, new Set()).map((item) => item.url)).toEqual(['/one.png'])
  })

  it('keeps the old pictures until the new one is ready', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png')]),
      question('u2'),
      message('a2', 'assistant', [{ type: 'text', content: 'Working on it' }]),
    ]

    expect(liveStageMedia(messages, new Set()).map((item) => item.url)).toEqual(['/one.png'])
  })

  it('replaces the old pictures once new ones are ready', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png')]),
      question('u2'),
      message('a2', 'assistant', [image('/new.png')]),
    ]

    expect(liveStageMedia(messages, new Set()).map((item) => item.url)).toEqual(['/new.png'])
  })

  it('leaves out audio and parts without a url', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [{ type: 'audio', url: '/a.mp3' }, { type: 'image' }]),
    ]

    expect(liveStageMedia(messages, new Set())).toEqual([])
  })

  const rendering = (id: string, state: string, type = 'image', lost = false): Message =>
    ({
      ...message(id, 'assistant', [{ type: 'text', content: '' }]),
      mediaJob: { jobId: `job-${id}`, type, state, lost },
    }) as Message

  it('shows a placeholder while a picture is being made, in place of the old one', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png')]),
      question('u2'),
      rendering('a2', 'running'),
    ]

    expect(liveStageMedia(messages, new Set())).toEqual([
      { id: 'a2:pending', type: 'image', url: '', pending: true },
    ])
  })

  it('replaces the placeholder with the finished picture', () => {
    const done = { ...rendering('a2', 'done'), parts: [image('/new.png')] } as Message

    const shown = liveStageMedia([question('u2'), done], new Set())

    expect(shown.map((item) => [item.url, item.pending])).toEqual([['/new.png', undefined]])
  })

  it('shows no placeholder for a failed, lost or audio render', () => {
    const messages = [
      question('u1'),
      rendering('a1', 'failed'),
      rendering('a2', 'cancelled'),
      rendering('a3', 'running', 'image', true),
      rendering('a4', 'running', 'audio'),
    ]

    expect(liveStageMedia(messages, new Set())).toEqual([])
  })
})
