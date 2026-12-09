import { describe, expect, it } from 'vitest'
import { openingProjectTab, projectFilesLink } from '@/utils/projectLinks'

describe('project links', () => {
  it('points at the Files tab of a project', () => {
    expect(projectFilesLink('b1cc6fb1')).toEqual({
      name: 'project',
      params: { id: 'b1cc6fb1' },
      query: { tab: 'files' },
    })
  })

  it('opens the tab the link asked for', () => {
    expect(openingProjectTab('files', 3)).toBe('files')
    expect(openingProjectTab('ai', 3)).toBe('ai')
    expect(openingProjectTab('chats', 0)).toBe('chats')
  })

  it('opens on Chats without a wish, and on Files while the project has no chat', () => {
    expect(openingProjectTab(undefined, 3)).toBe('chats')
    expect(openingProjectTab(undefined, 0)).toBe('files')
  })

  it('ignores a tab it does not know', () => {
    expect(openingProjectTab('nonsense', 3)).toBe('chats')
    expect(openingProjectTab(['files', 'ai'], 3)).toBe('chats')
    expect(openingProjectTab(null, 0)).toBe('files')
  })
})
