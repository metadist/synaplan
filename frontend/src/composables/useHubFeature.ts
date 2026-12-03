import { getConfigSync } from '@/services/api/httpClient'

/**
 * Apps → Hub and the hub scopes of the key form (TOOLS.HUB_ENABLED).
 *
 * Lives here instead of stores/config.ts so the flag stays OTA-deliverable.
 */
export function isHubEnabled(): boolean {
  const features = getConfigSync().features as { toolsHubEnabled?: boolean } | undefined
  return features?.toolsHubEnabled === true
}
