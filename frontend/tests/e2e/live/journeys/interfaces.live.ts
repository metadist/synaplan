/**
 * The ways in that need no signed-in browser: the sign-in's captcha, the
 * servers behind the address, the OpenAI-compatible API and the guest chat.
 */
import { test } from '../support/fixtures'
import { allowedMember, hasCaptcha, runtimeConfig, type Identity } from '../support/app'
import { plantedWord } from '../support/documents'
import { LiveStop, must } from '../support/results'
import { ChatHelper } from '../../helpers/chat'
import { selectors } from '../../helpers/selectors'
import { TIMEOUTS } from '../../config/config'

/** How often the address is asked until every server has answered. */
const NODE_ATTEMPTS = 30

test.describe('Interfaces without a signed-in browser', () => {
  test('AUTH-01 a sign-in without a captcha token is refused', async ({ live, check }) => {
    test.setTimeout(15_000)
    await check('AUTH-01', {}, async () => {
      if (!hasCaptcha(await runtimeConfig(live))) {
        throw new LiveStop('skipped', 'not_applicable', 'the sign-in has no captcha')
      }
      // An address that cannot exist: the check never touches an account.
      const response = await fetch(`${live.apiUrl}/api/v1/auth/login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          email: `qa-live-${live.runId}@example.invalid`,
          password: plantedWord(),
        }),
      })
      must(response.status === 400, 'wrong_content', `the sign-in answered ${response.status}`)
      const body = (await response.json()) as { code?: string }
      must(body.code === 'SIGNUP_CHALLENGE_FAILED', 'wrong_content', 'refused for another reason')
    })
  })

  test('NODE-01 every server behind the address answers', async ({ live, check }) => {
    test.setTimeout(60_000)
    await check('NODE-01', {}, async () => {
      const seen = new Set<string>()
      const complete = (): boolean =>
        live.nodeNames.length > 0
          ? live.nodeNames.every((name) => seen.has(name))
          : seen.size >= live.nodeCount

      for (let attempt = 0; attempt < NODE_ATTEMPTS && !complete(); attempt++) {
        // A new connection each time: a kept one stays on one server.
        const response = await fetch(`${live.apiUrl}/api/v1/config/runtime`, {
          headers: { Connection: 'close' },
        })
        must(response.status === 200, 'no_answer', `a server answered ${response.status}`)
        const name = response.headers.get('x-synaplan-server')
        must(name !== null && name !== '', 'node_missing', 'the answer names no server')
        seen.add(name.toLowerCase())
      }
      must(complete(), 'node_missing', `${seen.size} of ${live.nodeCount} servers answered`)
    })
  })

  test('CORE-07 the OpenAI-compatible API answers with an API key', async ({
    live,
    sessions,
    check,
  }) => {
    test.setTimeout(60_000)
    await check('CORE-07', { model: true, account: 'core' }, async () => {
      if (!live.apiKey) throw new LiveStop('skipped', 'not_configured', 'LIVE_API_KEY is not set')
      const headers = { Authorization: `Bearer ${live.apiKey}`, 'Content-Type': 'application/json' }

      // The key acts as an account too: the same lock, and the account whose
      // budget the check just read.
      const me = await fetch(`${live.apiUrl}/api/v1/auth/me`, { headers })
      // 401: the key was revoked or is wrong, and a person has to make a new
      // one. That is the suite's trouble, not the installation's. A 403 is
      // the installation refusing every key of the account (its plan, a
      // paused platform): a new key would get the same, so it stays a fail.
      if (me.status === 401) {
        throw new LiveStop('skipped', 'access_expired', 'the API key is refused (401)')
      }
      must(me.status === 200, 'no_answer', `the API key's identity answered ${me.status}`)
      const owner = allowedMember(live, (await me.json()) as Identity, 'the owner of LIVE_API_KEY')
      if (owner !== (await sessions.get('core')).email) {
        throw new LiveStop(
          'blocked',
          'start_refused',
          'LIVE_API_KEY belongs to another account than core'
        )
      }

      const word = plantedWord()
      const response = await fetch(`${live.apiUrl}/v1/chat/completions`, {
        method: 'POST',
        headers,
        body: JSON.stringify({
          messages: [
            {
              role: 'user',
              content: `${live.marker}: Schreibe einen kurzen Satz mit dem Wort ${word}.`,
            },
          ],
          // Store nothing: the call leaves no chat behind that would need deleting.
          incognito: true,
        }),
      })
      must(response.status === 200, 'no_answer', `the API answered ${response.status}`)
      const body = (await response.json()) as { choices?: { message?: { content?: string } }[] }
      const text = body.choices?.[0]?.message?.content ?? ''
      must(text.toLowerCase().includes(word), 'wrong_content', 'the planted word is missing')
    })
  })

  test('CORE-08 a visitor without a session gets an answer in the guest chat', async ({
    page,
    live,
    check,
  }) => {
    test.setTimeout(120_000)
    // One short sentence, paid by no account: outside the daily budget, and
    // the guest chat it makes belongs to nobody the suite could delete it as.
    await check('CORE-08', { model: true }, async () => {
      if ((await runtimeConfig(live)).auth?.guestChatEnabled === false) {
        throw new LiveStop('skipped', 'not_applicable', 'the installation has no guest chat')
      }
      const session = page.waitForResponse(
        (response) =>
          new URL(response.url()).pathname.endsWith('/api/v1/guest/session') &&
          response.request().method() === 'POST',
        { timeout: TIMEOUTS.VERY_LONG }
      )
      await page.goto('/')
      const status = (await session).status()
      // The installation gives each address a few guest chats a day.
      if (status === 429)
        throw new LiveStop('skipped', 'guest_limit', 'guest limit of this address')
      must(status === 200, 'no_answer', `the guest session answered ${status}`)

      const word = plantedWord()
      const chat = new ChatHelper(page)
      await page.locator(selectors.chat.textInput).waitFor({ state: 'visible' })
      const before = await chat.sendMessage(
        `${live.marker}: Schreibe einen kurzen Satz, in dem das Wort ${word} vorkommt.`
      )
      const answer = await chat.waitForAnswer(before, true)
      must(answer.includes(word), 'wrong_content', 'the planted word is missing')
    })
  })
})
