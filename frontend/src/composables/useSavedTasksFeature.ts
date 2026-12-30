import { getConfigSync } from '@/services/api/httpClient'

/**
 * Saved Tasks feature flag (SAVEDTASKS.ENABLED, delivered via runtime config).
 *
 * Lives here instead of stores/config.ts on purpose: that store holds the
 * runtime config itself, and a feature flag only reads it.
 *
 * getConfigSync() reads a reactive ref, so calls inside computed() or template
 * expressions re-evaluate when the runtime config loads.
 */
export function isSavedTasksEnabled(): boolean {
  return getConfigSync().features?.savedTasks === true
}
