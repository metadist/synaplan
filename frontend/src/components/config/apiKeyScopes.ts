/** What the person picks on the key form, and the scopes each choice mints. */

export type HubGrant = 'none' | 'read' | 'write'

export interface ScopeChoices {
  iamRead: boolean
  iamManage: boolean
  computeRun: boolean
  /** Synaplan's own tools on its MCP server (chat, knowledge, memories). */
  mcpServer: boolean
  hub: HubGrant
}

export function noScopeChoices(): ScopeChoices {
  return { iamRead: false, iamManage: false, computeRun: false, mcpServer: false, hub: 'none' }
}

/**
 * Scopes for a new key. Nothing chosen keeps the legacy full access
 * (`webhooks:*`), which never includes the hub: the hub is always chosen.
 */
export function scopesFor(choices: ScopeChoices, computeEnabled: boolean): string[] {
  const scopes: string[] = []
  if (choices.iamRead) scopes.push('iam:read')
  if (choices.iamManage) scopes.push('iam:manage')
  if (choices.computeRun && computeEnabled) {
    scopes.push('compute:run', 'desktop:messages', 'desktop:files')
  }
  if (choices.mcpServer) scopes.push('desktop:mcp')
  if (choices.hub !== 'none') scopes.push(`hub:${choices.hub}`)
  return scopes.length === 0 ? ['webhooks:*'] : scopes
}
