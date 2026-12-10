import { describe, expect, it } from 'vitest'
import { noScopeChoices, scopesFor } from '@/components/config/apiKeyScopes'

describe('scopesFor', () => {
  it('gives gateway access only when nothing is chosen, never the hub', () => {
    expect(scopesFor(noScopeChoices(), true)).toEqual(['api'])
  })

  it('mints exactly the hub grant that was chosen', () => {
    expect(scopesFor({ ...noScopeChoices(), hub: 'read' }, false)).toEqual(['hub:read'])
    expect(scopesFor({ ...noScopeChoices(), hub: 'write' }, false)).toEqual(['hub:write'])
  })

  it('combines the hub with the MCP server and the other areas', () => {
    expect(
      scopesFor({ ...noScopeChoices(), iamRead: true, mcpServer: true, hub: 'write' }, false)
    ).toEqual(['iam:read', 'desktop:mcp', 'hub:write'])
  })

  it('adds file work only while it is available', () => {
    const choices = { ...noScopeChoices(), computeRun: true }
    expect(scopesFor(choices, true)).toEqual(['compute:run', 'desktop:messages', 'desktop:files'])
    expect(scopesFor(choices, false)).toEqual(['api'])
  })
})
