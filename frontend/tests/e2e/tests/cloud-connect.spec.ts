import { createServer } from 'node:http'
import type { AddressInfo } from 'node:net'
import { createHash, generateKeyPairSync, randomBytes, sign, type KeyObject } from 'node:crypto'
import { request as playwrightRequest, type APIRequestContext } from '@playwright/test'
import { test, expect, type Page } from '../test-setup'
import { deleteUser, loginViaApi, openApp, provisionUser } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/**
 * A cloud (Nextcloud, ownCloud) connects to Synaplan with OAuth2, Synaplan
 * being the authorization server. The person allows it on /connect/cloud and
 * disconnects it under Apps › Connected.
 *
 * The spec plays the cloud's server the way the Nextcloud app does: it
 * registers with a key of its own, an administrator approves it, it pushes the
 * authorization request (PAR, PKCE) with a signed client assertion, waits on a
 * loopback port for the browser to bring the code back, and trades the code
 * for tokens. The browser walks the person's part on the real stack.
 *
 * A cloud acts for a person on a paid plan once the install sells plans
 * (OAuthBearerAuthenticator), so the person is a PRO account of its own.
 *
 * What the server does on each step (refused codes, the notice to the cloud,
 * other links staying) is proven in backend/tests/Controller/OAuth. This spec
 * proves the pages and the server work together. Deterministic and
 * provider-free (@ci). Afterwards the cloud is revoked, which removes its link,
 * and the person is deleted.
 */
const KEY_ID = 'e2e-cloud-key'
const ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'

interface CloudStandIn {
  /** host:port, as Synaplan names the cloud */
  host: string
  origin: string
  redirectUri: string
  /** The callback the browser made, once it arrives. */
  callback: Promise<URL>
  close: () => Promise<void>
}

/** The cloud's OAuth callback, on loopback where the browser can reach it. */
async function startCloudStandIn(): Promise<CloudStandIn> {
  let arrived!: (url: URL) => void
  const callback = new Promise<URL>((resolve) => {
    arrived = resolve
  })
  const server = createServer((req, res) => {
    const url = new URL(req.url ?? '/', 'http://127.0.0.1')
    if (url.pathname !== '/callback') {
      res.writeHead(404).end()
      return
    }
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' })
    res.end('<!doctype html><title>Cloud</title><p id="cloud-answer">Back in the cloud</p>')
    arrived(url)
  })
  await new Promise<void>((listening) => server.listen(0, '127.0.0.1', listening))
  const host = `127.0.0.1:${(server.address() as AddressInfo).port}`
  return {
    host,
    origin: `http://${host}`,
    redirectUri: `http://${host}/callback`,
    callback,
    close: () => new Promise<void>((closed) => server.close(() => closed())),
  }
}

function base64Url(data: Buffer | string): string {
  return Buffer.from(data).toString('base64url')
}

/** private_key_jwt (RFC 7523): the cloud signs each call to PAR and token. */
function clientAssertion(clientId: string, audience: string, key: KeyObject): string {
  const now = Math.floor(Date.now() / 1000)
  const header = base64Url(JSON.stringify({ alg: 'RS256', typ: 'JWT', kid: KEY_ID }))
  const claims = base64Url(
    JSON.stringify({
      iss: clientId,
      sub: clientId,
      aud: audience,
      jti: randomBytes(12).toString('hex'),
      iat: now,
      exp: now + 60,
    })
  )
  const signature = sign('sha256', Buffer.from(`${header}.${claims}`), key)
  return `${header}.${claims}.${base64Url(signature)}`
}

/** Take the session of an API login into the page, without the login form. */
async function useSession(page: Page, signedIn: APIRequestContext): Promise<void> {
  await page.context().clearCookies()
  await page.context().addCookies((await signedIn.storageState()).cookies)
  await page.addInitScript(() => {
    localStorage.setItem('sh', '1')
  })
}

/** What the cloud gets when it reads the person's files with this token: status and body. */
async function readFilesWith(cloudApi: APIRequestContext, accessToken: string): Promise<string> {
  const response = await cloudApi.get(`${getApiUrl()}/api/v1/files`, {
    headers: { Authorization: `Bearer ${accessToken}` },
  })
  return `${response.status()} ${(await response.text()).slice(0, 200)}`
}

test.describe('@ci Cloud connect', () => {
  test('a person allows a cloud on the consent page and disconnects it under Apps › Connected', async ({
    page,
  }) => {
    const api = getApiUrl()
    const run = randomBytes(4).toString('hex')
    const externalId = `ada-${run}`
    const person = { user: `e2e-cloud-${run}@test.synaplan.com`, pass: `Cloud-${run}-Pass1!` }
    const { privateKey, publicKey } = generateKeyPairSync('rsa', { modulusLength: 2048 })
    const cloud = await startCloudStandIn()
    // The cloud's server has no session; it holds only its key and, later, the person's tokens.
    const cloudApi = await playwrightRequest.newContext()
    const adminApi = await playwrightRequest.newContext()
    const personApi = await playwrightRequest.newContext()
    let adminCookie = ''
    let clientId = ''

    try {
      adminCookie = await loginViaApi(adminApi, CREDENTIALS.getAdminCredentials())
      await provisionUser(adminApi, { email: person.user, password: person.pass, level: 'PRO' })
      await loginViaApi(personApi, person)
      await useSession(page, personApi)

      const discovery = await cloudApi.get(`${api}/.well-known/oauth-authorization-server`)
      expect(discovery.status(), await discovery.text()).toBe(200)
      const server = (await discovery.json()) as {
        pushed_authorization_request_endpoint: string
        token_endpoint: string
      }

      await test.step('Arrange: the cloud registers and waits until an administrator approves it', async () => {
        const registered = await cloudApi.post(`${api}/oauth/register`, {
          data: {
            software_id: 'nextcloud',
            client_uri: cloud.origin,
            redirect_uris: [cloud.redirectUri],
            grant_types: ['authorization_code', 'refresh_token'],
            token_endpoint_auth_method: 'private_key_jwt',
            jwks: {
              keys: [
                { ...publicKey.export({ format: 'jwk' }), kid: KEY_ID, use: 'sig', alg: 'RS256' },
              ],
            },
          },
        })
        expect(registered.status(), await registered.text()).toBe(201)
        const client = (await registered.json()) as { client_id: string; status: string }
        clientId = client.client_id
        expect(client.status).toBe('pending')

        const approved = await adminApi.post(
          `${api}/api/v1/admin/platform-links/instances/${clientId}/approve`,
          { headers: { Cookie: adminCookie } }
        )
        expect(approved.status(), await approved.text()).toBe(200)
      })

      const verifier = randomBytes(32).toString('hex')
      const state = randomBytes(8).toString('hex')
      let requestUri = ''
      await test.step('Arrange: the cloud pushes the request for the account signed in to it', async () => {
        const pushed = await cloudApi.post(`${api}/oauth/par`, {
          form: {
            response_type: 'code',
            redirect_uri: cloud.redirectUri,
            state,
            code_challenge: base64Url(createHash('sha256').update(verifier).digest()),
            code_challenge_method: 'S256',
            external_id: externalId,
            client_assertion_type: ASSERTION_TYPE,
            client_assertion: clientAssertion(
              clientId,
              server.pushed_authorization_request_endpoint,
              privateKey
            ),
          },
        })
        expect(pushed.status(), await pushed.text()).toBe(201)
        requestUri = ((await pushed.json()) as { request_uri: string }).request_uri
      })

      await test.step('Act: the person allows the cloud and the browser goes back to it', async () => {
        await page.goto(
          `${api}/oauth/authorize?client_id=${encodeURIComponent(clientId)}&request_uri=${encodeURIComponent(requestUri)}`
        )
        const consent = page.locator(selectors.clouds.consentReady)
        await expect(consent).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(consent).toContainText(externalId)
        await expect(consent).toContainText(cloud.host)
        await expect(page.locator(selectors.clouds.signedInAs)).toContainText(person.user)

        await page.locator(selectors.clouds.connect).click()
        await expect(page.locator('#cloud-answer')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      })

      let accessToken = ''
      await test.step('Assert: the cloud trades the code for a token that reads the files', async () => {
        const callback = await cloud.callback
        expect(callback.searchParams.get('state')).toBe(state)
        const issued = await cloudApi.post(`${api}/oauth/token`, {
          form: {
            grant_type: 'authorization_code',
            code: callback.searchParams.get('code') ?? '',
            redirect_uri: cloud.redirectUri,
            code_verifier: verifier,
            client_assertion_type: ASSERTION_TYPE,
            client_assertion: clientAssertion(clientId, server.token_endpoint, privateKey),
          },
        })
        expect(issued.status(), await issued.text()).toBe(200)
        accessToken = ((await issued.json()) as { access_token: string }).access_token
        expect(await readFilesWith(cloudApi, accessToken)).toMatch(/^200 /)
      })

      await test.step('Act: Apps › Connected lists the cloud, and the person disconnects it', async () => {
        await openApp(page)
        await page.locator(selectors.nav.sidebarV2Channels).click()
        const apps = page.locator(selectors.nav.panelGroup('apps'))
        await expect(apps).toBeVisible({ timeout: TIMEOUTS.SHORT })
        await apps.locator(selectors.nav.flyoutLinkApps).click()
        await expect(page.locator(selectors.apps.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await page.locator(selectors.apps.tabConnected).click()
        await page.locator(selectors.apps.card('nextcloud')).click()

        const link = page.locator(selectors.clouds.link).filter({ hasText: externalId })
        await expect(link).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(link).toContainText(cloud.host)
        await link.locator(selectors.clouds.disconnect).click()
        await page.locator(selectors.dialog.confirmBtn).click()

        const outcome = await Promise.race([
          page
            .locator(selectors.notification.success)
            .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
            .then(() => 'disconnected' as const),
          page
            .locator(selectors.notification.error)
            .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
            .then(() => 'error' as const),
        ])
        expect(outcome).toBe('disconnected')
      })

      await test.step('Assert: the cloud is refused, and the link stays gone after a reload', async () => {
        expect(await readFilesWith(cloudApi, accessToken)).toMatch(/^401 /)

        await page.reload()
        // The person has no other cloud, so the panel ends empty, and not because the list failed.
        await expect(page.locator(selectors.clouds.linksEmpty)).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(selectors.clouds.loadError)).toHaveCount(0)
      })
    } finally {
      if (clientId) {
        // Revoking the cloud also removes the link if the test stopped before Disconnect.
        await adminApi.delete(`${api}/api/v1/admin/platform-links/instances/${clientId}`, {
          headers: { Cookie: adminCookie },
        })
      }
      await deleteUser(adminApi, person.user)
      await adminApi.dispose()
      await personApi.dispose()
      await cloudApi.dispose()
      await cloud.close()
    }
  })
})
