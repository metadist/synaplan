/**
 * The mobile app calls the API from another origin. The browser then asks the
 * server whether it may send a header, and a header that is missing from
 * `allow_headers` in `nelmio_cors.yaml` stops the request before it is sent.
 * The web version is same-origin and never shows the mistake.
 *
 * This reads every header name the web layer writes and wants it in both
 * lists. Found are quoted names with a hyphen: an object key, an assignment
 * `headers['X-…'] =`, a `set`, `append` or `setRequestHeader` call, a constant
 * `…HEADER = 'X-…'`, and any other quoted `X-…`. An unquoted single word such
 * as `Prefer: …` is not found.
 *
 * Before a name goes into the lists: any website may send it after that, so
 * the header must grant nothing by itself.
 *
 * Run it with: node --test tests/cors-allows-sent-headers.test.mjs
 */
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')

const CORS = 'backend/config/packages/nelmio_cors.yaml'
const SOURCE = 'frontend/src'

/** Not our code: written by the generator from the API description. */
const GENERATED = 'frontend/src/generated/'

const NAME = `['"\`]([A-Z][A-Za-z]*(?:-[A-Za-z]+)+)['"\`]`
const WAYS_TO_SEND = [
  new RegExp(`[{,]\\s*${NAME}\\s*:`, 'g'),
  new RegExp(`\\[\\s*${NAME}\\s*\\]\\s*=(?!=)`, 'g'),
  new RegExp(`\\.(?:set|append|setRequestHeader)\\(\\s*${NAME}`, 'g'),
  new RegExp(`HEADER\\w*\\s*=[^\\n]*?${NAME}`, 'g'),
  /['"`](X-[A-Za-z]+(?:-[A-Za-z]+)*)['"`]/g,
]

function headersIn(source) {
  return WAYS_TO_SEND.flatMap((way) => [...source.matchAll(way)].map((match) => match[1]))
}

/** Header name in lower case → the files that send it. */
function sentHeaders() {
  const sent = new Map()
  for (const entry of readdirSync(join(root, SOURCE), { recursive: true })) {
    const path = `${SOURCE}/${entry}`
    if (!/\.(ts|vue|js)$/.test(path) || path.startsWith(GENERATED)) continue
    for (const name of headersIn(readFileSync(join(root, path), 'utf8'))) {
      const files = sent.get(name.toLowerCase()) ?? new Set()
      sent.set(name.toLowerCase(), files.add(path))
    }
  }
  return sent
}

function allowLists() {
  const lists = [...readFileSync(join(root, CORS), 'utf8').matchAll(/allow_headers:\s*\[([^\]]*)\]/g)]
  return lists.map(([, list]) => [...list.matchAll(/'([^']+)'/g)].map(([, name]) => name.toLowerCase()))
}

test('every way to write a header is found', () => {
  const samples = {
    "headers: { 'Idempotency-Key': id }": ['Idempotency-Key'],
    "headers['X-One'] = '1'": ['X-One', 'X-One'],
    "headers.set('If-Match', tag)": ['If-Match'],
    "xhr.setRequestHeader('Last-Event-ID', id)": ['Last-Event-ID'],
    "export const TRACE_HEADER = 'Trace-Parent'": ['Trace-Parent'],
    "response.headers.get('Retry-After')": [],
    "widget.autoOpen ? 'Auto-open' : 'Manual'": [],
  }
  for (const [source, expected] of Object.entries(samples)) {
    assert.deepEqual(headersIn(source), expected, source)
  }
})

test('the API lets another origin send every header the web layer sends', () => {
  const sent = sentHeaders()
  assert.ok(sent.has('idempotency-key'), 'the scan no longer finds the header of a research start')

  const lists = allowLists()
  assert.equal(lists.length, 2, `${CORS} no longer holds two allow_headers lists on one line each`)

  for (const allowed of lists) {
    const missing = [...sent]
      .filter(([name]) => !allowed.includes(name))
      .map(([name, files]) => `${name} (${[...files].join(', ')})`)
    assert.deepEqual(missing, [], `missing from allow_headers in ${CORS}`)
  }
})
