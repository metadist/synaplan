import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import test from 'node:test'

/**
 * AGENTS.md, "Configured from the environment". Partners install with the
 * Helm chart and configure the instance from env files only, so a billing
 * setting an operator cannot find in the documentation does not exist for
 * them. This test keeps the list in the code and the table in
 * docs/CONFIGURATION.md, "Seats and billing", the same.
 */

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const ENUM_FILE = 'backend/src/Service/Billing/BillingSetting.php'
const DOC_FILE = 'docs/CONFIGURATION.md'
const SECTION = '## Seats and billing'

/** `MARKUP_PERCENT` → `CONFIG_BILLING_MARKUP_PERCENT`, as ConfigEnvOverride::envVarFor() derives it. */
function envVarFor(setting) {
  const normalized = `BILLING_${setting}`.replace(/[^A-Za-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
  return `CONFIG_${normalized.toUpperCase()}`
}

/** The BCONFIG setting names of the enum cases. */
function settingsInCode() {
  const source = readFileSync(join(root, ENUM_FILE), 'utf8')
  return [...source.matchAll(/^\s*case\s+[A-Z][A-Z0-9_]*\s*=\s*'([^']+)'\s*;/gm)].map(match => match[1])
}

/** The text of the section, from its heading to the next heading of the same level. */
function billingSection() {
  const doc = readFileSync(join(root, DOC_FILE), 'utf8')
  const start = doc.indexOf(`\n${SECTION}`)
  assert.notEqual(start, -1, `${DOC_FILE} has no section "${SECTION}"`)
  const next = doc.indexOf('\n## ', start + 1)
  return next === -1 ? doc.slice(start) : doc.slice(start, next)
}

test('the code lists at least one billing setting', () => {
  // An empty list means the pattern above no longer matches the enum.
  assert.ok(settingsInCode().length > 0, `no case found in ${ENUM_FILE}`)
})

test('every billing setting in the code has its variable in the documentation', () => {
  const section = billingSection()
  const missing = settingsInCode()
    .map(envVarFor)
    .filter(name => !section.includes(`\`${name}\``))
  assert.deepEqual(missing, [], `add these to "${SECTION}" in ${DOC_FILE}`)
})

test('the documentation names no billing pin the code does not read', () => {
  const known = new Set(settingsInCode().map(envVarFor))
  const documented = [...billingSection().matchAll(/`(CONFIG_BILLING_[A-Z0-9_]+)`/g)].map(match => match[1])
  const stale = [...new Set(documented)].filter(name => !known.has(name))
  assert.deepEqual(stale, [], `these are in ${DOC_FILE} and not in ${ENUM_FILE}`)
})
