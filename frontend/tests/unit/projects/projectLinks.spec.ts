import { describe, expect, it } from 'vitest'
import {
  asksForWorkspaceTab,
  openingProjectTab,
  openingWorkspaceTab,
  projectFilesLink,
} from '@/utils/projectLinks'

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

  it('opens the page in two panes on Files, and one column in the chat', () => {
    expect(openingWorkspaceTab(undefined, true)).toBe('files')
    expect(openingWorkspaceTab(undefined, false)).toBe('chat')
  })

  it('opens the page in two panes on the tab the link asked for', () => {
    expect(openingWorkspaceTab('ai', true)).toBe('ai')
    expect(openingWorkspaceTab('tasks', true)).toBe('tasks')
    expect(openingWorkspaceTab('calendar', false)).toBe('calendar')
    expect(openingWorkspaceTab('files', false)).toBe('files')
  })

  it('opens the page in two panes on the Overview once the board has something', () => {
    expect(openingWorkspaceTab(undefined, true, true)).toBe('overview')
    expect(openingWorkspaceTab(undefined, true, false)).toBe('files')
    expect(openingWorkspaceTab(undefined, false, true)).toBe('chat')
    expect(openingWorkspaceTab('files', true, true)).toBe('files')
    expect(openingWorkspaceTab('overview', true, false)).toBe('overview')
  })

  it('knows a link that asks for a tab beside the chat', () => {
    expect(asksForWorkspaceTab('overview')).toBe(true)
    expect(asksForWorkspaceTab('ai')).toBe(true)
    expect(asksForWorkspaceTab('chat')).toBe(false)
    expect(asksForWorkspaceTab(undefined)).toBe(false)
    expect(asksForWorkspaceTab(['files'])).toBe(false)
  })

  it('has no chat tab to ask for: the chat is a pane', () => {
    expect(openingWorkspaceTab('chat', true)).toBe('files')
    expect(openingWorkspaceTab('chats', true)).toBe('files')
    expect(openingWorkspaceTab('chats', false)).toBe('chat')
  })
})
