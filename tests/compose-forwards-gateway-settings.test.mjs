import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

// deploy/compose.yaml hands the backend, the worker and the scheduler a fixed
// list of variables. A coding-gateway setting that is missing from that list
// cannot be set from deploy/.env: Compose drops the line without a word, and
// the page keeps showing the stored value. The list of settings is the one in
// MessagesGatewayConfig, so a new setting fails here until it is forwarded.

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (...parts) => readFileSync(join(ROOT, ...parts), 'utf8')

const CONFIG_CLASS = read(
  'backend',
  'src',
  'Service',
  'MessagesGateway',
  'MessagesGatewayConfig.php'
)
const COMPOSE = read('deploy', 'compose.yaml')
const SELFHOST_ENV = read('deploy', 'selfhost.env.example')

/** The value of every `KEY_*` constant of the class, by constant name. */
const constants = new Map(
  [...CONFIG_CLASS.matchAll(/public const (KEY_[A-Z0-9_]+) = '([A-Z0-9_]+)';/g)].map((match) => [
    match[1],
    match[2],
  ])
)

/** The settings a list constant (`SWITCHES`, `VALUES`) names. */
const settingsOf = (list) => {
  const body = new RegExp(`public const ${list} = \\[([^\\]]*)\\];`).exec(CONFIG_CLASS)
  assert.ok(body, `MessagesGatewayConfig::${list} was not found`)
  return [...body[1].matchAll(/self::(KEY_[A-Z0-9_]+)/g)].map((match) => {
    const setting = constants.get(match[1])
    assert.ok(setting, `MessagesGatewayConfig::${match[1]} has no value this test can read`)
    return setting
  })
}

const VARIABLES = [
  ...settingsOf('SWITCHES').map((setting) => `FEATURE_MESSAGES_GATEWAY_${setting}`),
  ...settingsOf('VALUES').map((setting) => `CONFIG_MESSAGES_GATEWAY_${setting}`),
]

/** The lines of the block every application role merges into its environment. */
const appEnvironment = () => {
  const lines = COMPOSE.split('\n')
  const start = lines.findIndex((line) => line.startsWith('x-app-environment:'))
  assert.notEqual(start, -1, 'deploy/compose.yaml has no x-app-environment block')
  const length = lines.slice(start + 1).findIndex((line) => /^\S/.test(line))
  return lines.slice(start + 1, length === -1 ? undefined : start + 1 + length)
}

test('the settings are read from the class', () => {
  assert.ok(VARIABLES.includes('FEATURE_MESSAGES_GATEWAY_ENABLED'))
  assert.ok(VARIABLES.includes('CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL'))
  assert.equal(new Set(VARIABLES).size, VARIABLES.length)
})

test('deploy/compose.yaml forwards every coding-gateway setting with an empty default', () => {
  const block = appEnvironment()
  const wrong = VARIABLES.filter((name) => !block.includes(`  ${name}: "\${${name}:-}"`))
  assert.deepEqual(
    wrong,
    [],
    'Each of these needs the line `NAME: "${NAME:-}"` in x-app-environment. The default stays ' +
      'empty: a value there would pin the setting and lock it on the Coding clients page.'
  )
})

test('deploy/compose.yaml forwards no coding-gateway variable the application does not read', () => {
  const forwarded = appEnvironment()
    .map((line) => /^ {2}((?:FEATURE|CONFIG)_MESSAGES_GATEWAY_[A-Z0-9_]+):/.exec(line)?.[1])
    .filter(Boolean)
  assert.deepEqual(
    forwarded.filter((name) => !VARIABLES.includes(name)),
    []
  )
})

test('deploy/selfhost.env.example names only coding-gateway variables that exist', () => {
  const named = [
    ...SELFHOST_ENV.matchAll(/^#?\s*((?:FEATURE|CONFIG)_MESSAGES_GATEWAY_[A-Z0-9_]+)=/gm),
  ].map((match) => match[1])
  assert.ok(named.length > 0, 'the template no longer shows a coding-gateway variable')
  assert.deepEqual(
    named.filter((name) => !VARIABLES.includes(name)),
    []
  )
})
