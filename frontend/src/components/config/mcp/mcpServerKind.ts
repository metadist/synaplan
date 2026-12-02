import type { McpServer } from '@/services/api/mcpServersApi'

/** The paired cloud's server is set up by the installation: no address, no key, no sign-in to edit. */
export const isBuiltInMcpServer = (server: McpServer): boolean =>
  (server.auth_mode as string | undefined) === 'oidc'

/** Tokens of a sign-in are kept, so they can be cleared. */
export const hasMcpOAuthTokens = (server: McpServer): boolean =>
  server.oauth_status === 'connected' || server.oauth_status === 'reauth_required'
