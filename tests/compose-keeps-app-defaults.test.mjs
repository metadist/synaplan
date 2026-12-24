import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

// deploy/compose.yaml passes a variable on in one of two ways. A line with a
// fallback (`NAME: "${NAME:-}"`) always sets the variable in the container, to
// an empty value when deploy/.env does not hold it. A set variable wins over
// the default the application declares in backend/config/services.yaml, so
// that form is right only where the application's default is empty too. A
// line without a value (`NAME:`) sets the variable only when deploy/.env holds
// it, and the application's default stays in force otherwise.
//
// Single sign-on is the case that needs the second form: the scopes, the role
// claims and the administrator roles have defaults, and an empty value for
// one of them breaks the sign-in of an install that never touched it.

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (...parts) => readFileSync(join(ROOT, ...parts), 'utf8')

const COMPOSE = read('deploy', 'compose.yaml')
const SERVICES = read('backend', 'config', 'services.yaml')
const TEMPLATE = read('deploy', 'selfhost.env.example')

/** The variables every application role receives. */
const appEnvironment = () => {
  const start = COMPOSE.indexOf('\nx-app-environment:')
  assert.notEqual(start, -1, 'deploy/compose.yaml has no x-app-environment block')
  return COMPOSE.slice(start, COMPOSE.indexOf('\nx-app-volumes:', start))
}

/** Names listed without a value: passed on only when the env file holds them. */
const passedThrough = () =>
  [...appEnvironment().matchAll(/^ {2}([A-Z][A-Z0-9_]*):[ \t]*$/gm)].map((match) => match[1])

/** Names listed with an empty fallback: always set, empty when not given. */
const setEmptyWhenMissing = () =>
  [...appEnvironment().matchAll(/^ {2}([A-Z][A-Z0-9_]*): "\$\{\1:-\}"[ \t]*$/gm)].map(
    (match) => match[1]
  )

/** The application's defaults that are not empty: `env(NAME): 'value'`. */
const appDefaults = () => {
  const defaults = new Map()
  for (const match of SERVICES.matchAll(/^\s+env\(([A-Z][A-Z0-9_]*)\):\s*'([^']+)'\s*$/gm)) {
    defaults.set(match[1], match[2])
  }
  return defaults
}

/** Every variable the service configuration reads, whatever processors it uses. */
const readByServices = () =>
  new Set([...SERVICES.matchAll(/%env\(([^)]+)\)%/g)].map((match) => match[1].split(':').pop()))

const PROXY = ['SYMFONY_TRUSTED_PROXIES', 'SYMFONY_TRUSTED_HEADERS']

test('the stack passes on every single sign-on variable the application reads', () => {
  const signOn = [...readByServices()].filter((name) => name.startsWith('OIDC_')).sort()
  assert.ok(
    signOn.includes('OIDC_DISCOVERY_URL'),
    'services.yaml no longer reads OIDC_DISCOVERY_URL'
  )
  const passed = new Set(passedThrough())
  assert.deepEqual(
    signOn.filter((name) => !passed.has(name)),
    [],
    'Add each of these to x-app-environment in deploy/compose.yaml as a line without a value, and a row to docs/CONFIGURATION_SELFHOST.md.'
  )
})

test('the stack passes on the two variables that name a reverse proxy', () => {
  const passed = new Set(passedThrough())
  assert.deepEqual(
    PROXY.filter((name) => !passed.has(name)),
    []
  )
})

test('a name passed on without a value is one the application knows', () => {
  const known = readByServices()
  assert.deepEqual(
    passedThrough().filter((name) => !known.has(name) && !PROXY.includes(name)),
    [],
    'backend/config/services.yaml reads none of these.'
  )
})

test('no line with an empty fallback replaces a default of the application', () => {
  const defaults = appDefaults()
  assert.ok(
    defaults.has('OIDC_SCOPES'),
    'services.yaml no longer declares a default for OIDC_SCOPES'
  )
  assert.deepEqual(
    setEmptyWhenMissing().filter((name) => defaults.has(name)),
    [],
    'The application has a default for these. Write the line without a value, or give it the same fallback.'
  )
})

test('the template sets no such variable to an empty value', () => {
  const defaults = appDefaults()
  const emptied = passedThrough().filter(
    (name) => defaults.has(name) && new RegExp(`^${name}=[ \\t]*$`, 'm').test(TEMPLATE)
  )
  assert.deepEqual(
    emptied,
    [],
    'An empty line in deploy/.env reaches the container as an empty value. Comment the line out.'
  )
})
