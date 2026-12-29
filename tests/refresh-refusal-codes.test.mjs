/**
 * The client ends a session only on a code it knows
 * (`SESSION_ENDED_CODES` in `frontend/src/services/api/refreshVerdict.ts`).
 * So the list has to hold every code with which `POST /api/v1/auth/refresh`
 * refuses, and no code the endpoint does not send.
 *
 * A refusal that is missing from the list leaves people on the reconnect
 * screen when their session has ended. A code that is listed and no longer
 * sent is dead weight that hides a rename. Both fail here.
 *
 * Run it with: node --test tests/refresh-refusal-codes.test.mjs
 */
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (path) => readFileSync(join(root, path), 'utf8')

const CLIENT = 'frontend/src/services/api/refreshVerdict.ts'
const CONTROLLER = 'backend/src/Controller/AuthController.php'

/** Constants the endpoint names in place of a literal, and where their value is. */
const CONSTANTS = {
  'AccountAccess::SUSPENDED': ['backend/src/Security/AccountAccess.php', 'SUSPENDED'],
  'OidcProviderUnavailableException::ERROR_CODE': [
    'backend/src/Service/Auth/OidcProviderUnavailableException.php',
    'ERROR_CODE',
  ],
}

/** Answers of the endpoint that are no refusal: the client tries again. */
const NOT_A_REFUSAL = ['OIDC_PROVIDER_UNAVAILABLE']

function clientCodes() {
  const list = read(CLIENT).match(/SESSION_ENDED_CODES[^=]*=\s*\[([^\]]*)\]/)
  assert.ok(list, `${CLIENT} no longer declares SESSION_ENDED_CODES as a list`)
  return [...list[1].matchAll(/'([^']+)'/g)].map((match) => match[1])
}

function constantValue(name) {
  const known = CONSTANTS[name]
  assert.ok(known, `${CONTROLLER} names the code ${name}: add where its value is to CONSTANTS`)
  const [path, constant] = known
  const value = read(path).match(new RegExp(`const ${constant} = '([^']+)'`))
  assert.ok(value, `${path} no longer declares ${constant} as a string`)
  return value[1]
}

/**
 * Every `'code' => …` between the refresh action and the logout route: the
 * action, its impersonation and OIDC branches, and their helpers. The
 * suspended-account answer is built above them and is added by name.
 */
function endpointCodes() {
  const source = read(CONTROLLER)
  const from = source.indexOf('public function refresh(')
  const to = source.indexOf("#[Route('/logout'")
  assert.ok(
    from > 0 && to > from,
    `${CONTROLLER}: the refresh action is no longer above the logout route`
  )

  const region = source.slice(from, to)
  assert.ok(
    region.includes('accountSuspendedResponse('),
    `${CONTROLLER}: the refresh action no longer refuses a suspended account through accountSuspendedResponse()`
  )

  const codes = [constantValue('AccountAccess::SUSPENDED')]
  for (const [, literal, constant] of region.matchAll(
    /'code'\s*=>\s*(?:'([^']+)'|([A-Za-z_\\]+::[A-Z_]+))/g
  )) {
    codes.push(literal ?? constantValue(constant))
  }
  assert.equal(
    codes.length - 1,
    [...region.matchAll(/'code'\s*=>/g)].length,
    `${CONTROLLER}: a code of the refresh action is neither a string nor a class constant`
  )
  return [...new Set(codes)].filter((code) => !NOT_A_REFUSAL.includes(code))
}

test('the client knows every code with which the refresh endpoint ends a session', () => {
  const known = clientCodes()
  const missing = endpointCodes().filter((code) => !known.includes(code))
  assert.deepEqual(
    missing,
    [],
    `Add to SESSION_ENDED_CODES in ${CLIENT}, or to NOT_A_REFUSAL here when the answer does not end the session`
  )
})

test('the client lists no code the refresh endpoint does not send', () => {
  const sent = endpointCodes()
  const stale = clientCodes().filter((code) => !sent.includes(code))
  assert.deepEqual(
    stale,
    [],
    `Remove from SESSION_ENDED_CODES in ${CLIENT}, or restore the code in ${CONTROLLER}`
  )
})

test('an answer the client tries again is not on its list', () => {
  const known = clientCodes()
  assert.deepEqual(
    NOT_A_REFUSAL.filter((code) => known.includes(code)),
    []
  )
})
