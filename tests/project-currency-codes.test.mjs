import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

// The currency select of a project offers a short list; the server holds the
// list of codes it takes. A code only the select knows would be refused when
// a person picks it.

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
const select = codesAfter(
  read('frontend/src/utils/projectCurrencies.ts'),
  'export const PROJECT_CURRENCIES ='
)

test('both lists are read', () => {
  assert.ok(server.length > 100, `the server list has ${server.length} codes`)
  assert.ok(select.length >= 5, `the select has ${select.length} codes`)
})

test('the server takes every currency the select offers', () => {
  assert.deepEqual(
    select.filter((code) => !server.includes(code)),
    []
  )
})

test('no code stands twice in a list', () => {
  assert.equal(new Set(server).size, server.length)
  assert.equal(new Set(select).size, select.length)
})

test('the currencies of the account languages are offered', () => {
  for (const code of ['EUR', 'USD', 'TRY']) {
    assert.ok(select.includes(code), code)
  }
})
