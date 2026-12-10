/** What the person picks on the key form, and the scopes each choice mints. */

export type HubGrant = 'none' | 'read' | 'write'

export interface ScopeChoices {
  /** The model gateway: chat completions, models, embeddings, images, messages. */
  api: boolean
  /** Everything the account can do (`*`), except managing keys. */
  fullAccess: boolean
  iamRead: boolean
  iamManage: boolean
  computeRun: boolean
  /** Synaplan's own tools on its MCP server (chat, knowledge, memories). */
  mcpServer: boolean
  hub: HubGrant
}

/** The form's starting point: API access, nothing else. */
export function defaultScopeChoices(): ScopeChoices {
  return {
    api: true,
    fullAccess: false,
    iamRead: false,
    iamManage: false,
    computeRun: false,
    mcpServer: false,
    hub: 'none',
  }
}

/** Nothing ticked. A key needs at least one scope, so this cannot be created. */
export function noScopeChoices(): ScopeChoices {
  return { ...defaultScopeChoices(), api: false }
}

/**
 * Scopes for a new key. Full access is `*` alone; otherwise each ticked area
 * adds its scopes. An empty list means nothing was chosen: the form refuses
 * it, as the server does.
 */
export function scopesFor(choices: ScopeChoices, computeEnabled: boolean): string[] {
  if (choices.fullAccess) return ['*']
  const scopes: string[] = []
  if (choices.api) scopes.push('api')
  if (choices.iamRead) scopes.push('iam:read')
  if (choices.iamManage) scopes.push('iam:manage')
  if (choices.computeRun && computeEnabled) {
    scopes.push('compute:run', 'desktop:messages', 'desktop:files')
  }
  if (choices.mcpServer) scopes.push('desktop:mcp')
  if (choices.hub !== 'none') scopes.push(`hub:${choices.hub}`)
  return scopes
}
