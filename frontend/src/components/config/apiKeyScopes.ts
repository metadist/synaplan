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
 * Scopes for a new key. Nothing chosen gives `api`: the model gateway and
 * nothing else. The hub is only ever chosen.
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
  return scopes.length === 0 ? ['api'] : scopes
}
