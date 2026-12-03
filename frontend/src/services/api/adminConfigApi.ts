/**
 * Admin System Configuration API
 *
 * SECURITY: All endpoints require admin access. Sensitive values are always masked.
 */
import { z } from 'zod'
import { PostAdminConfigBrandingResetResponseSchema } from '@/generated/api-schemas'
import { httpClient } from './httpClient'

// === Zod Schemas for Runtime Validation ===

const ConfigFieldSchemaZ = z.object({
  tab: z.string(),
  section: z.string(),
  type: z.enum(['text', 'password', 'url', 'email', 'number', 'boolean', 'select']),
  sensitive: z.boolean(),
  description: z.string(),
  default: z.string(),
  source: z.enum(['env', 'database']).optional(),
  options: z.array(z.string()).optional(),
  /** Example value shown inside the input; the description stays above it as help text. */
  placeholder: z.string().optional(),
  /**
   * Set when another surface is the one editor for this field (instance
   * provider keys → AI infrastructure › Providers & keys). The value is still
   * reported read-only; PUT /values answers 422 for it.
   */
  managedBy: z.enum(['ai-infrastructure']).optional(),
})

const ConfigSectionZ = z.object({
  label: z.string(),
  fields: z.array(z.string()),
})

const ConfigTabZ = z.object({
  label: z.string(),
  sections: z.record(z.string(), ConfigSectionZ),
})

const ConfigSchemaZ = z.object({
  tabs: z.record(z.string(), ConfigTabZ),
  fields: z.record(z.string(), ConfigFieldSchemaZ),
})

const ConfigValueZ = z.object({
  value: z.string(),
  isSet: z.boolean(),
  isMasked: z.boolean(),
  effectiveForMe: z.string().optional(),
  hasPersonalOverride: z.boolean().optional(),
  // Set when an explicit environment variable pins the setting, so the stored
  // value is inert until the operator removes it.
  envOverride: z.boolean().optional(),
  effectiveValue: z.string().optional(),
  /** The variable that pins the setting (FEATURE_*, CONFIG_*, REGISTRATION_ENABLED, …). */
  envVar: z.string().optional(),
  /** For managed provider keys: where the key in force comes from. */
  keySource: z.enum(['db', 'env', 'none']).optional(),
})

const ConfigBackupZ = z.object({
  id: z.string(),
  timestamp: z.string(),
  size: z.number(),
})

const TestConnectionResultZ = z.object({
  success: z.boolean(),
  message: z.string(),
  details: z.record(z.string(), z.unknown()).optional().nullable(),
})

// API Response schemas
const GetSchemaResponseZ = z.object({
  success: z.literal(true),
  schema: ConfigSchemaZ,
})

const GetValuesResponseZ = z.object({
  success: z.literal(true),
  values: z.record(z.string(), ConfigValueZ),
})

const UpdateValueResponseZ = z.object({
  success: z.boolean(),
  requiresRestart: z.boolean().optional(),
  error: z.string().optional(),
})

const GetBackupsResponseZ = z.object({
  success: z.literal(true),
  backups: z.array(ConfigBackupZ),
})

const RestoreBackupResponseZ = z.object({
  success: z.boolean(),
  message: z.string(),
})

// === Inferred Types from Schemas ===

export type ConfigFieldSchema = z.infer<typeof ConfigFieldSchemaZ>
export type ConfigSection = z.infer<typeof ConfigSectionZ>
export type ConfigTab = z.infer<typeof ConfigTabZ>
export type ConfigSchema = z.infer<typeof ConfigSchemaZ>
export type ConfigValue = z.infer<typeof ConfigValueZ>
export type ConfigBackup = z.infer<typeof ConfigBackupZ>
export type TestConnectionResult = z.infer<typeof TestConnectionResultZ>
export type ResetBrandingStyleResult = z.infer<typeof PostAdminConfigBrandingResetResponseSchema>

// === API Functions ===

/**
 * Get configuration schema with field definitions.
 */
export async function getConfigSchema(): Promise<ConfigSchema> {
  const response = await httpClient('/api/v1/admin/config/schema', {
    schema: GetSchemaResponseZ,
  })
  return response.schema
}

/**
 * Get current configuration values (sensitive fields masked).
 */
export async function getConfigValues(): Promise<Record<string, ConfigValue>> {
  const response = await httpClient('/api/v1/admin/config/values', {
    schema: GetValuesResponseZ,
  })
  return response.values
}

/**
 * Update a configuration value.
 */
export async function updateConfigValue(
  key: string,
  value: string
): Promise<{ success: boolean; requiresRestart?: boolean; error?: string }> {
  return httpClient('/api/v1/admin/config/values', {
    method: 'PUT',
    body: JSON.stringify({ key, value }),
    schema: UpdateValueResponseZ,
  })
}

/**
 * Reset the branding style (colors + fonts) to the defaults.
 * Name, logos, legal links, navigation and attribution are kept.
 */
export async function resetBrandingStyle(): Promise<ResetBrandingStyleResult> {
  return httpClient('/api/v1/admin/config/branding/reset', {
    method: 'POST',
    schema: PostAdminConfigBrandingResetResponseSchema,
  })
}

/**
 * Test connection to a service.
 */
export async function testConnection(service: string): Promise<TestConnectionResult> {
  return httpClient(`/api/v1/admin/config/test/${service}`, {
    method: 'POST',
    schema: TestConnectionResultZ,
  })
}

/**
 * Get list of available backups.
 */
export async function getConfigBackups(): Promise<ConfigBackup[]> {
  const response = await httpClient('/api/v1/admin/config/backups', {
    schema: GetBackupsResponseZ,
  })
  return response.backups
}

/**
 * Restore configuration from a backup.
 */
export async function restoreConfigBackup(
  backupId: string
): Promise<{ success: boolean; message: string }> {
  return httpClient(`/api/v1/admin/config/restore/${backupId}`, {
    method: 'POST',
    schema: RestoreBackupResponseZ,
  })
}
