import { describe, expect, it } from 'vitest'
import { defaultScopeChoices, noScopeChoices, scopesFor } from '@/components/config/apiKeyScopes'

describe('scopesFor', () => {
  it('starts with gateway access only, never the hub', () => {
    expect(scopesFor(defaultScopeChoices(), true)).toEqual(['api'])
  })

  it('mints nothing when every choice is cleared, so the form can refuse it', () => {
    expect(scopesFor(noScopeChoices(), true)).toEqual([])
  })

  it('adds each ticked area to the gateway', () => {
    expect(scopesFor({ ...defaultScopeChoices(), iamRead: true }, false)).toEqual([
      'api',
      'iam:read',
    ])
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
    expect(scopesFor(choices, false)).toEqual([])
  })

  it('mints only the wildcard for full access, whatever else is ticked', () => {
    expect(
      scopesFor({ ...defaultScopeChoices(), fullAccess: true, iamManage: true, hub: 'read' }, true)
    ).toEqual(['*'])
  })
})
