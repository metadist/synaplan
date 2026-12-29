import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

// The currency select of a project offers every code the server takes, the
// most used ones first. A code only the select knows would be refused when a
// person picks it; a code only the server knows could be given to a project
// by a cost and then never be picked again.

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (path) => readFileSync(join(root, path), 'utf8')

/** The three-letter codes inside the first bracket after `marker`. */
function codesAfter(source, marker) {
  const start = source.indexOf(marker)
  assert.notEqual(start, -1, `${marker} not found`)
  const open = source.indexOf('[', start)
  const list = source.slice(open, source.indexOf(']', open))
  return [...list.matchAll(/'([A-Z]{3})'/g)].map((match) => match[1])
}

const server = codesAfter(
  read('backend/src/Service/Project/ProjectCurrencyCode.php'),
  'private const CODES ='
)
const app = read('frontend/src/utils/projectCurrencies.ts')
const common = codesAfter(app, 'export const PROJECT_CURRENCIES =')
const others = codesAfter(app, 'export const OTHER_CURRENCIES =')
const select = [...common, ...others]

test('the lists are read', () => {
  assert.ok(server.length > 100, `the server list has ${server.length} codes`)
  assert.ok(common.length >= 5, `the select has ${common.length} codes in its first group`)
  assert.ok(others.length > 100, `the select has ${others.length} codes in its second group`)
})

test('the server takes every currency the select offers', () => {
  assert.deepEqual(
    select.filter((code) => !server.includes(code)),
    []
  )
})

test('the select offers every currency the server takes', () => {
  assert.deepEqual(
    server.filter((code) => !select.includes(code)),
    []
  )
})

test('no code stands twice', () => {
  assert.equal(new Set(server).size, server.length)
  assert.equal(new Set(select).size, select.length)
})

test('the currencies of the account languages are among the first', () => {
  for (const code of ['EUR', 'USD', 'TRY']) {
    assert.ok(common.includes(code), code)
  }
})
