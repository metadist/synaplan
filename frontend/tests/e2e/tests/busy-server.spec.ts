import type { APIRequestContext } from '@playwright/test'
import { expect, test } from '../test-setup'
import { getApiUrl } from '../config/config'
import { getAuthHeaders, openApp } from '../helpers/auth'
import { CREDENTIALS } from '../config/credentials'
import { ChatHelper } from '../helpers/chat'
import { selectors } from '../helpers/selectors'
import {
  createWidgetViaApi,
  deleteWidgetViaApi,
  openWidgetChat,
  startCustomerSite,
} from '../helpers/widget'

/** Hold the single stream worker with chained slow streams (~35 s each) until released. */
async function holdStreamWorker(request: APIRequestContext): Promise<() => Promise<void>> {
  const api = getApiUrl()
  const login = await request.post(`${api}/api/v1/auth/login`, {
    data: { email: 'demo@synaplan.com', password: 'demo123' },
  })
  expect(login.ok(), 'demo login').toBeTruthy()
  const created = await request.post(`${api}/api/v1/chats`, {
    data: { title: 'busy hold' },
  })
  const createdBody = (await created.json()) as { chat?: { id?: number }; id?: number }
  const holdChatId = createdBody.chat?.id ?? createdBody.id
  expect(holdChatId, 'hold chat id').toBeTruthy()
  const holdUrl = `${api}/api/v1/messages/stream?chatId=${holdChatId}&message=${encodeURIComponent('Tell me a short story about a lighthouse.')}`
  let holding = true
  const hold = (async () => {
    while (holding) {
      await request.post(holdUrl, { timeout: 60_000 }).catch(() => null)
    }
  })()
  return async () => {
    holding = false
    await hold.catch(() => null)
    await request.delete(`${api}/api/v1/chats/${holdChatId}`)
  }
}

/**
 * AU3: one stream worker and a one-second wait. The second slow chat stream
 * is refused with the server_busy body while a short request still answers.
 * Runs only on the busy overlay (docker-compose.busy.yml). The dev stack is
 * classic mode and does not take this path.
 */
test.describe('@busy a full stream pool answers at once', () => {
  test('the chat says busy, retries, and gives the text back', async ({ page, request }) => {
    test.setTimeout(180_000)
    const prompt = 'Summarise the attached report'

    const release = await holdStreamWorker(request)

    try {
      await openApp(page)
      const chat = new ChatHelper(page)
      await chat.startNewChat()
      await chat.sendMessage(prompt)

      // While the transport retries, the answer area says what is happening.
      await expect(page.getByTestId('processing-timeline')).toContainText('Synaplan is busy', {
        timeout: 15_000,
      })

      // After the retries the sentence says nothing was sent, and the text
      // is back in the composer.
      await expect(page.getByText(/Your message was not sent/)).toBeVisible({ timeout: 60_000 })
      await expect(page.getByTestId('input-chat-message')).toHaveValue(prompt)

      // Try again sends the same text once more: the composer clears and
      // the prompt is back in the conversation (no duplicate was stored).
      await page.getByTestId('btn-notification-action').click()
      await expect(page.getByTestId('input-chat-message')).toHaveValue('')
      await expect(page.getByTestId('message-container').first()).toContainText(prompt)
    } finally {
      await release()
    }
  })

  test('a widget on another origin says busy, retries, and gives the text back', async ({
    browser,
    request,
    credentials,
  }) => {
    test.setTimeout(180_000)
    const api = getApiUrl()
    const prompt = 'When do you open?'

    const site = await startCustomerSite()
    const widget = await createWidgetViaApi(request, credentials, `Busy widget ${Date.now()}`, {
      websiteUrl: `http://${site.host}`,
    })
    // Not the `page` fixture: its route makes Playwright answer the CORS
    // preflight, and the server's own answer is what this test is about.
    const context = await browser.newContext({ storageState: undefined })
    const release = await holdStreamWorker(request)

    try {
      const page = await context.newPage()
      const refusals: number[] = []
      page.on('response', (response) => {
        if (response.url().endsWith('/message') && response.request().method() === 'POST') {
          refusals.push(response.status())
        }
      })
      await page.goto(site.widgetPageUrl(widget.widgetId, api))

      // What the mobile app sends: a token header, so a preflight comes first.
      await expect
        .poll(
          () =>
            page.evaluate(async (url) => {
              try {
                const response = await fetch(url, {
                  method: 'POST',
                  headers: { Authorization: 'Bearer none', 'Content-Type': 'application/json' },
                  body: '{}',
                })
                return {
                  status: response.status,
                  retryAfter: response.headers.get('Retry-After'),
                  body: await response.json(),
                }
              } catch (error) {
                return String(error)
              }
            }, `${api}/api/v1/messages/stream`),
          { timeout: 20_000 }
        )
        .toEqual({
          status: 503,
          retryAfter: '5',
          body: { error: 'server_busy', retryAfter: 5 },
        })

      await openWidgetChat(page)
      const host = page.locator(selectors.widget.host)
      await host.locator(selectors.widget.input).fill(prompt)
      await host.locator(selectors.widget.sendButton).click()

      await expect(host.getByText(/Synaplan is busy — your answer starts/)).toBeVisible({
        timeout: 15_000,
      })
      await expect(host.getByText(/Your message was not sent/)).toBeVisible({ timeout: 60_000 })
      await expect(host.locator(selectors.widget.input)).toHaveValue(prompt)
      expect(refusals, 'the first try and three retries').toEqual([503, 503, 503, 503])
    } finally {
      await release()
      await context.close()
      await site.close()
      await deleteWidgetViaApi(request, credentials, widget.widgetId)
    }
  })

  test('the second slow stream is busy and a short request still answers', async ({ request }) => {
    const api = getApiUrl()

    const login = await request.post(`${api}/api/v1/auth/login`, {
      data: { email: 'demo@synaplan.com', password: 'demo123' },
    })
    expect(login.ok(), 'demo login').toBeTruthy()

    const created = await request.post(`${api}/api/v1/chats`, {
      data: { title: 'busy server' },
    })
    expect(created.ok(), 'create chat').toBeTruthy()
    const createdBody = (await created.json()) as { chat?: { id?: number }; id?: number }
    const chatId = createdBody.chat?.id ?? createdBody.id
    expect(chatId, 'chat id').toBeTruthy()

    const streamUrl = `${api}/api/v1/messages/stream?chatId=${chatId}&message=${encodeURIComponent('Tell me a short story about a lighthouse.')}`
    const started = Date.now()
    const healthPromise = request
      .get(`${api}/api/health`, { timeout: 5_000 })
      .then((response) => ({ response, elapsedMs: Date.now() - started }))
    const [first, second, health] = await Promise.all([
      request.post(streamUrl, { timeout: 60_000 }),
      request.post(streamUrl, { timeout: 60_000 }),
      healthPromise,
    ])

    const statuses = [first.status(), second.status()].sort((a, b) => a - b)
    expect(statuses, 'one stream is admitted and the other is refused').toEqual([200, 503])
    expect(health.response.ok(), 'the api pool still answers /api/health').toBeTruthy()
    expect(health.elapsedMs, 'the short request was not held for the stream').toBeLessThan(5_000)

    const busy = first.status() === 503 ? first : second
    expect(busy.headers()['retry-after']).toBe('5')
    expect(busy.headers()['access-control-allow-origin']).toBe('*')
    expect(busy.headers()['access-control-expose-headers']).toBe('Retry-After')
    expect(busy.headers()['access-control-allow-credentials']).toBeUndefined()
    const body = (await busy.json()) as { error?: string; retryAfter?: number }
    expect(body).toEqual({ error: 'server_busy', retryAfter: 5 })

    await request.delete(`${api}/api/v1/chats/${chatId}`)
  })
})

/**
 * Only FrankenPHP's own busy answer (text/plain) is replaced. A 503 the
 * application sends keeps its code and sentence; a paused sign-up once
 * reached the register page as "server_busy".
 */
test.describe('@busy an application 503 keeps its own answer', () => {
  test('a paused sign-up says it is paused, not busy', async ({ request }) => {
    const api = getApiUrl()
    const admin = await getAuthHeaders(request, CREDENTIALS.getAdminCredentials())
    const setPaused = (value: string) =>
      request.put(`${api}/api/v1/admin/config/values`, {
        headers: admin,
        data: { key: 'SIGNUP_PAUSED', value },
      })

    expect((await setPaused('true')).ok(), 'pause sign-up').toBeTruthy()
    try {
      const refused = await request.post(`${api}/api/v1/auth/register`, {
        data: { email: `paused-${Date.now()}@test.synaplan.com`, password: 'PausedPass123!' },
      })
      expect(refused.status()).toBe(503)
      expect(await refused.json()).toMatchObject({ code: 'SIGNUP_PAUSED' })
    } finally {
      await setPaused('false')
    }
  })
})
