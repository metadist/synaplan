import { getConfigSync } from '@/services/api/httpClient'

/**
 * IAM groups feature flag (IAM.GROUPS_ENABLED, delivered via runtime config).
 *
 * Lives here instead of stores/config.ts on purpose: that store holds the
 * runtime config itself, and a feature flag only reads it.
 *
 * getConfigSync() reads a reactive ref, so calls inside computed() or template
 * expressions re-evaluate when the runtime config loads.
 */
export function isIamGroupsEnabled(): boolean {
  return getConfigSync().features?.iamGroups === true
}

export function isIamSharingEnabled(): boolean {
  return getConfigSync().features?.iamSharing === true
}

/**
 * Projects can be shared here (PROJECTS.SHARING_ENABLED on top of sharing
 * itself). Whether the person may invite says each project of the list.
 */
export function isProjectSharingEnabled(): boolean {
  return isIamSharingEnabled() && getConfigSync().features?.projectSharing === true
}

export function isIamImpersonationDisabled(): boolean {
  return getConfigSync().features?.iamImpersonationDisabled === true
}

export function isIamPoliciesEnabled(): boolean {
  return getConfigSync().features?.iamPolicies === true
}

/** The partner registry (IAM.PARTNERS_ENABLED): Sales partners, My partners, My customers. */
export function isIamPartnersEnabled(): boolean {
  return getConfigSync().features?.iamPartners === true
}
