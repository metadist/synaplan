import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

// docs/CONFIGURATION_SELFHOST.md is the list a self-hoster reads to learn what
// deploy/.env can hold. deploy/compose.yaml passes on a fixed list of names
// and drops every other line of that file without a message, so the page is
// only worth something while it names exactly what the compose file reads.

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (...parts) => readFileSync(join(ROOT, ...parts), 'utf8')

const COMPOSE = read('deploy', 'compose.yaml')
const PAGE = read('docs', 'CONFIGURATION_SELFHOST.md')
const SERVICES = read('backend', 'config', 'services.yaml')

/** The application's own default of a variable, from `env(NAME): 'value'`. */
const appDefault = (name) => {
  const match = SERVICES.match(new RegExp(`^\\s+env\\(${name}\\):\\s*'([^']*)'\\s*$`, 'm'))
  return match ? match[1] : ''
}

/**
 * The names `x-app-environment` lists without a value. Compose passes such a
 * name on only when the env file or the shell holds it, so the default is the
 * application's own.
 */
const passedThrough = () => {
  const start = COMPOSE.indexOf('\nx-app-environment:')
  const block = COMPOSE.slice(start, COMPOSE.indexOf('\nx-app-volumes:', start))
  return [...block.matchAll(/^ {2}([A-Z][A-Z0-9_]*):[ \t]*$/gm)].map((match) => match[1])
}

/**
 * Every name the compose file takes from the environment, with its default.
 * A doubled dollar sign is a literal one for the container shell, not Compose
 * interpolation, so those are left out.
 */
const composeVariables = () => {
  const variables = new Map()
  for (const match of COMPOSE.matchAll(/(?<!\$)\$\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}$]*)\})?/g)) {
    if (!variables.has(match[1]) || match[2]) variables.set(match[1], match[2] ?? '')
  }
  for (const name of passedThrough()) variables.set(name, appDefault(name))
  return variables
}

/** The text between a second-level heading and the next one. */
const section = (heading) => {
  const start = PAGE.indexOf(`\n## ${heading}\n`)
  assert.notEqual(start, -1, `the page has no "## ${heading}" section`)
  const end = PAGE.indexOf('\n## ', start + 1)
  return PAGE.slice(start, end === -1 ? undefined : end)
}

/** Table rows of the list: the names in the first cell and the text of the second. */
const documentedRows = () =>
  section('Variables the stack reads')
    .split('\n')
    .filter((line) => line.startsWith('| `'))
    .map((line) => {
      const cells = line.split('|').map((cell) => cell.trim())
      return {
        names: [...cells[1].matchAll(/`([A-Z_][A-Z0-9_]*)`/g)].map((match) => match[1]),
        second: cells[2],
      }
    })

test('the page lists every variable deploy/compose.yaml reads', () => {
  const documented = new Set(documentedRows().flatMap((row) => row.names))
  assert.deepEqual(
    [...composeVariables().keys()].filter((name) => !documented.has(name)).sort(),
    [],
    'Add a row for each of these to "Variables the stack reads" in docs/CONFIGURATION_SELFHOST.md.'
  )
})

test('the page lists no variable deploy/compose.yaml does not read', () => {
  const variables = composeVariables()
  const documented = documentedRows().flatMap((row) => row.names)
  assert.deepEqual(
    documented.filter((name) => !variables.has(name)),
    [],
    'The stack ignores these names, so the list must not promise them.'
  )
  assert.equal(new Set(documented).size, documented.length, 'a variable has two rows')
})

test('the page shows the default that applies on this stack', () => {
  const variables = composeVariables()
  const wrong = []
  for (const row of documentedRows()) {
    for (const name of row.names) {
      const fallback = variables.get(name)
      if (fallback && !row.second.includes('`' + fallback + '`')) wrong.push(`${name}: ${fallback}`)
    }
  }
  assert.deepEqual(
    wrong,
    [],
    'The "Default" cell of these rows differs from deploy/compose.yaml, or from backend/config/services.yaml for a name the stack passes on without a value.'
  )
})

test('the recipe names variables the stack really does not pass on', () => {
  const recipe = section('A variable the stack does not read')
  const variables = composeVariables()
  // The lines of the two example files: `NAME: "${NAME}"` and `NAME=value`.
  const named = [...recipe.matchAll(/^\s*([A-Z][A-Z0-9_]+)(?:=|: )/gm)].map((match) => match[1])
  assert.ok(named.length > 0, 'the recipe no longer names an example variable')
  assert.deepEqual(
    named.filter((name) => variables.has(name)),
    [],
    'deploy/compose.yaml passes these on now. Move them into the list and pick another example.'
  )
})
