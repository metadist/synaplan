import { test, expect, request as playwrightRequest } from '@playwright/test'
import type { APIRequestContext } from '@playwright/test'
import { loginViaOidcButton, retrieveOidcAccessToken } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { TIMEOUTS } from '../config/config'

/**
 * The MCP server of the paired cloud (PLATFORM_LINKS_OIDC_CLOUD_MCP_URL): a
 * person signed in to Synaplan through Keycloak asks in the chat, and Synaplan
 * reads their OpenCloud with OpenCloud's MCP server, without a second sign-in.
 *
 * Synaplan sends the server the person's Keycloak token; the server takes it
 * because it names the server's client (opencloud-mcp), and exchanges it for a
 * token for OpenCloud. The realm is strict (_docker/keycloak/setup.sh): no
 * audience mappers, no client with full scope, and OpenCloud takes only tokens
 * for itself. A wrong step anywhere leaves the folder out of the answer.
 *
 * The test provider answers as the model: `mcp:<tool> {arguments}` in the
 * message makes it plan that one call on the connection that offers the tool,
 * with the call's text as the reply.
 *
 * Needs docker-compose.test.opencloud.yml with --profile oidc --profile
 * opencloud. @opencloud routes it into the chromium-opencloud project and its
 * own CI job.
 */

const USER = { name: 'testuser', email: 'testuser@synaplan.com', password: 'testpass123' }
const OPENCLOUD_URL = process.env.OPENCLOUD_URL || 'https://host.docker.internal:9201'

/** OpenCloud as the person, with a token of OpenCloud's own client. */
async function openCloudAs(ctx: APIRequestContext) {
  const token = await retrieveOidcAccessToken({
    clientId: 'opencloud',
    username: USER.name,
    password: USER.password,
    // openid: OpenCloud asks Keycloak's userinfo who a token belongs to
    scope: 'openid profile email',
  })
  const headers = { Authorization: `Bearer ${token}` }

  // The first request makes the account; the personal space follows shortly.
  let personal: { id: string; name: string } | undefined
  await expect(async () => {
    const res = await ctx.get(`${OPENCLOUD_URL}/graph/v1.0/me/drives`, { headers })
    expect(res.status(), await res.text()).toBe(200)
    const drives = (await res.json()) as {
      value: Array<{ id: string; name: string; driveType: string }>
    }
    personal = drives.value.find((drive) => drive.driveType === 'personal')
    expect(personal, 'no personal space yet').toBeDefined()
  }).toPass({ timeout: TIMEOUTS.EXTREME })

  return {
    space: personal!.id,
    async mkcol(name: string) {
      const res = await ctx.fetch(
        `${OPENCLOUD_URL}/dav/spaces/${encodeURIComponent(personal!.id)}/${name}`,
        {
          method: 'MKCOL',
          headers,
        }
      )
      expect(res.status(), await res.text()).toBe(201)
    },
    async remove(name: string) {
      await ctx.delete(`${OPENCLOUD_URL}/dav/spaces/${encodeURIComponent(personal!.id)}/${name}`, {
        headers,
      })
    },
  }
}

test.describe('@ci @opencloud OpenCloud MCP server of the paired cloud', () => {
  test('a person asks in the chat and gets the answer from their own OpenCloud', async ({
    page,
  }) => {
    test.setTimeout(TIMEOUTS.EXTREME * 4)

    const ctx = await playwrightRequest.newContext({ ignoreHTTPSErrors: true })
    const cloud = await openCloudAs(ctx)
    // Something only this person's OpenCloud knows.
    const folder = `e2e-mcp-${Date.now()}`

    try {
      await test.step('Arrange: a folder in the personal space', async () => {
        await cloud.mkcol(folder)
      })

      await test.step('Arrange: sign in to Synaplan through Keycloak', async () => {
        await loginViaOidcButton(page, { user: USER.email, pass: USER.password })
      })

      const chat = new ChatHelper(page)
      await chat.startNewChat()

      const arguments_ = JSON.stringify({ space: cloud.space, path: '/' })
      const previousCount = await chat.sendMessage(
        `Which folders are in my OpenCloud? mcp:list_folder ${arguments_}`
      )
      const answer = await chat.waitForAnswer(previousCount, true)

      await test.step('Assert: the answer names the folder, read from OpenCloud as that person', async () => {
        expect(answer).toContain(folder)
      })
    } finally {
      await cloud.remove(folder).catch(() => undefined)
      await ctx.dispose()
    }
  })
})
