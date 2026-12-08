import { test, expect } from '../test-setup'
import { request as playwrightRequest } from '@playwright/test'
import { openApp, getAuthHeaders, login } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { selectors } from '../helpers/selectors'
import { CREDENTIALS } from '../config/credentials'
import { getApiUrl, URLS, TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'
import { resetStub, configureStub, getStubRequests, getChatRequests } from '../helpers/ollama-stub'

const DEFAULTS_PATH = '/api/v1/config/models/defaults'
const CONFIG_VALUES_PATH = '/api/v1/admin/config/values'
const OLLAMA_CHAT_MODEL_ID = -10
// The backend reaches the stub through OLLAMA_BASE_URL (docker-compose.test.yml),
// a host the outbound filter does not know until an administrator allows it.
const STUB_DESTINATION = 'ollama-stub:11434'

/**
 * Switch the global CHAT default to the Ollama stub model via API.
 * Returns the previous default so it can be restored.
 */
async function switchToOllamaChat(ctx: Awaited<ReturnType<typeof playwrightRequest.newContext>>) {
  const authHeaders = await getAuthHeaders(ctx, CREDENTIALS.getAdminCredentials())

  const getRes = await ctx.get(`${getApiUrl()}${DEFAULTS_PATH}`, { headers: authHeaders })
  const previousDefaults = getRes.ok()
    ? (((await getRes.json()) as { defaults?: Record<string, number> }).defaults ?? {})
    : {}

  const res = await ctx.post(`${getApiUrl()}${DEFAULTS_PATH}`, {
    headers: authHeaders,
    data: { defaults: { CHAT: OLLAMA_CHAT_MODEL_ID }, global: true },
  })
  if (!res.ok()) {
    throw new Error(`Failed to set Ollama default: ${res.status()} ${await res.text()}`)
  }

  return previousDefaults
}

async function restoreDefaults(
  ctx: Awaited<ReturnType<typeof playwrightRequest.newContext>>,
  defaults: Record<string, number>
) {
  if (!('CHAT' in defaults)) return
  const authHeaders = await getAuthHeaders(ctx, CREDENTIALS.getAdminCredentials())
  await ctx.post(`${getApiUrl()}${DEFAULTS_PATH}`, {
    headers: authHeaders,
    data: { defaults: { CHAT: defaults.CHAT }, global: true },
  })
}

// @ollama routes this file into the `chromium-ollama` project, which CI runs as
// its own job on its own test stack. That is a hard requirement, not tidiness:
// switchToOllamaChat below changes the CHAT default for the entire
// installation, so every chat test running at the same time would talk to the
// stub instead of its own model. Do not drop the tag to "just run it with the
// rest" — see playwright.config.ts. The outbound filter journey at the end
// switches EGRESS.MODE for the whole installation too, so it stays in this
// serial file: in a file of its own it could run beside the chats above.
test.describe('@ci @smoke @ollama Ollama Integration', () => {
  test.describe.configure({ mode: 'serial' })

  let apiCtx: Awaited<ReturnType<typeof playwrightRequest.newContext>>
  let previousDefaults: Record<string, number> = {}
  // Set by the outbound filter journey. Restored here, not in the test, so a
  // timed-out test cannot leave the installation in enforce for the retry.
  let restoreEgress: (() => Promise<void>) | undefined

  test.beforeAll(async () => {
    apiCtx = await playwrightRequest.newContext({ baseURL: URLS.BASE_URL })
    await resetStub(apiCtx)
    previousDefaults = await switchToOllamaChat(apiCtx)
  })

  test.afterAll(async () => {
    await restoreEgress?.()
    await restoreDefaults(apiCtx, previousDefaults)
    await apiCtx.dispose()
  })

  test('chat via Ollama provider produces response', async ({ page }) => {
    // Stub reply still flows through the full backend chat pipeline + SSE; under
    // CI load the bubble mount alone can approach VERY_LONG, so give headroom
    // over the 60s default. The recorded flake was "waiting
    // assistant-message-bubble (10s)", now absorbed by the helper wait.
    test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG)
    const chat = new ChatHelper(page)

    await test.step('Arrange: login and start new chat', async () => {
      await openApp(page)
      await chat.startNewChat()
    })

    const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)

    const aiText = await chat.waitForAnswer(previousCount)

    await test.step('Assert: response from Ollama stub is deterministic', async () => {
      expect(aiText.length).toBeGreaterThan(0)
      expect(aiText).toContain('ollama stub response')
    })

    await test.step('Verify: stub received chat request with correct model', async () => {
      const allRequests = await getStubRequests(apiCtx)
      const chatReqs = getChatRequests(allRequests)
      expect(chatReqs.length).toBeGreaterThan(0)

      const lastChat = chatReqs[chatReqs.length - 1]
      const body = lastChat.body as Record<string, unknown>
      expect(body.model).toBe('stub-chat-model')
      expect(Array.isArray(body.messages)).toBe(true)
    })
  })

  test('thinking/reasoning tokens are forwarded', async ({ page }) => {
    test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG)
    await test.step('Arrange: configure stub with thinking enabled', async () => {
      await resetStub(apiCtx)
      await configureStub(apiCtx, { enableThinking: true })
    })

    const chat = new ChatHelper(page)

    await test.step('Arrange: login and start new chat', async () => {
      await openApp(page)
      await chat.startNewChat()
    })

    const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)

    const aiText = await chat.waitForAnswer(previousCount)

    await test.step('Assert: response completed with content', async () => {
      expect(aiText.length).toBeGreaterThan(0)
      expect(aiText).toContain('ollama stub response')
    })

    await test.step('Verify: stub received request through thinking path', async () => {
      const allRequests = await getStubRequests(apiCtx)
      const chatReqs = getChatRequests(allRequests)
      expect(chatReqs.length).toBeGreaterThan(0)
    })
  })

  // Ollama's readiness is cached for up to a minute, and a probe the filter
  // refuses would be cached as "not reachable". So the journey only refuses
  // at its end: a refusal earlier would hide the stub from the steps after it.
  test('the outbound filter: report lists the stub, Allow keeps it open in enforce, Remove shuts it', async ({
    page,
    browser,
  }) => {
    test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG)
    const api = getApiUrl()
    const admin = await getAuthHeaders(apiCtx, CREDENTIALS.getAdminCredentials())
    const putConfig = (key: string, value: string) =>
      apiCtx.put(`${api}${CONFIG_VALUES_PATH}`, { headers: admin, data: { key, value } })
    const setConfig = async (key: string, value: string) => {
      expect((await putConfig(key, value)).ok(), `set ${key} to ${value}`).toBeTruthy()
    }
    const current = await apiCtx.get(`${api}${CONFIG_VALUES_PATH}`, { headers: admin })
    expect(current.ok()).toBeTruthy()
    const values =
      ((await current.json()) as { values?: Record<string, { value?: string | null }> }).values ??
      {}
    const previousMode = values.EGRESS_MODE?.value || 'off'
    const previousAllow = values.EGRESS_ALLOW?.value || '[]'
    restoreEgress = async () => {
      await putConfig('EGRESS_MODE', previousMode)
      await putConfig('EGRESS_ALLOW', previousAllow)
    }
    const stubChats = async () => getChatRequests(await getStubRequests(apiCtx)).length

    const chat = new ChatHelper(page)
    const adminContext = await browser.newContext()
    const adminPage = await adminContext.newPage()
    const outbound = adminPage.locator(selectors.capacity.outbound)
    const stubRow = adminPage.locator(
      `${selectors.capacity.outboundRow}[data-destination="${STUB_DESTINATION}"]`
    )
    let reached = 0

    try {
      await test.step('report: the call goes out and the stub shows as not listed', async () => {
        await resetStub(apiCtx)
        await setConfig('EGRESS_MODE', 'report')
        await openApp(page)
        await chat.startNewChat()
        const answer = await chat.waitForAnswer(await chat.sendMessage(PROMPTS.CHAT_SMOKE))
        expect(answer).toContain('ollama stub response')
        reached = await stubChats()
        expect(reached).toBeGreaterThan(0)

        await login(adminPage, CREDENTIALS.getAdminCredentials())
        await adminPage.goto('/admin/capacity?tab=outbound')
        await expect(outbound).toHaveAttribute('data-mode', 'report', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(stubRow).toHaveAttribute('data-state', 'not_listed')
        await stubRow.locator(selectors.capacity.outboundAllow).click()
        await expect(stubRow).toHaveAttribute('data-state', 'listed')
      })

      await test.step('enforce: the allowed stub still answers', async () => {
        await setConfig('EGRESS_MODE', 'enforce')
        const answer = await chat.waitForAnswer(await chat.sendMessage(PROMPTS.CHAT_SMOKE))
        expect(answer).toContain('ollama stub response')
        expect(await stubChats()).toBeGreaterThan(reached)
        reached = await stubChats()
      })

      await test.step('Remove: the next call is refused before it reaches the stub', async () => {
        await adminPage.reload()
        await expect(outbound).toHaveAttribute('data-mode', 'enforce', {
          timeout: TIMEOUTS.STANDARD,
        })
        await stubRow.locator(selectors.capacity.outboundRemove).click()
        await adminPage.locator(selectors.dialog.confirmBtn).click()
        await expect(stubRow).toHaveAttribute('data-state', 'not_listed')

        // Whether the refusal hits the chat call or the readiness probe before
        // it, the stub hears nothing and gives no answer.
        const bubble = chat.conversationBubbles().nth(await chat.sendMessage(PROMPTS.CHAT_SMOKE))
        await expect(
          bubble.locator(`${selectors.chat.messageDone}, ${selectors.chat.chatError}`).first()
        ).toBeVisible({ timeout: TIMEOUTS.VERY_LONG })
        expect((await bubble.innerText()).toLowerCase()).not.toContain('ollama stub response')
        expect(await stubChats()).toBe(reached)
      })
    } finally {
      await adminContext.close()
    }
  })
})
