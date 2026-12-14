import { test, expect, type Page } from '../test-setup'
import { login, openApp } from '../helpers/auth'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/**
 * Apps → Hub: a person shares the services they connected with their own
 * apps, and a key with a hub permission reaches them through Synaplan.
 *
 * The journeys against the real backend walk what only the server can break:
 * the page parses the hub responses, and a key made with a hub choice carries
 * exactly that scope. The mocked journeys walk the states a fresh test
 * account cannot reach without a tool server: share, Undo, a service that
 * only works in the browser, and a failed load.
 *
 * Deterministic and provider-free (@ci). The key it makes is removed again.
 */

type Level = 'off' | 'read' | 'all'

interface Service {
  kind: 'mcp' | 'custom'
  id: number
  name: string
  enabled: boolean
  shareable: boolean
  level: Level
  tools: number | null
  note: 'browser_only' | 'disabled' | null
}

const json = (data: unknown, status = 200) => ({
  status,
  contentType: 'application/json',
  body: JSON.stringify(data),
})

const WIKI_TOOLS = [
  { name: 'mcp__41__search', description: 'Find pages', sideEffect: 'read', permission: 'auto' },
  {
    name: 'mcp__41__edit_page',
    description: 'Change a page',
    sideEffect: 'write',
    permission: 'approve',
  },
] as const

/**
 * A stand-in for the hub API that applies a level the way the server does:
 * Read only reaches the read tools, Read and write all of them.
 */
async function mockHubApi(page: Page, options: { failFirstLoad?: boolean } = {}) {
  const state = {
    services: [
      {
        kind: 'mcp',
        id: 41,
        name: 'Wiki',
        enabled: true,
        shareable: true,
        level: 'off',
        tools: 2,
        note: null,
      },
      {
        kind: 'mcp',
        id: 42,
        name: 'Cloud files',
        enabled: true,
        shareable: false,
        level: 'off',
        tools: null,
        note: 'browser_only',
      },
    ] as Service[],
    puts: [] as Array<{ path: string; body: unknown }>,
    failures: options.failFirstLoad ? 1 : 0,
  }
  const tools = () => {
    const wiki = state.services[0]
    if (wiki.level === 'off') return []
    return WIKI_TOOLS.filter((tool) => wiki.level === 'all' || tool.sideEffect === 'read').map(
      (tool) => ({
        ...tool,
        title: `Wiki · ${tool.name.split('__')[2]}`,
        inputSchema: { type: 'object', properties: {} },
        service: { kind: 'mcp', id: 41, name: 'Wiki' },
        annotations: {},
      })
    )
  }

  await page.route('**/api/v1/hub/sharing', (route) => {
    if (state.failures > 0) {
      state.failures -= 1
      return route.fulfill(json({ success: false, error: 'unavailable' }, 500))
    }
    return route.fulfill(json({ success: true, services: state.services }))
  })
  await page.route('**/api/v1/hub/sharing/*/*', (route) => {
    const path = new URL(route.request().url()).pathname
    const body = route.request().postDataJSON() as { level: Level }
    state.puts.push({ path, body })
    const id = Number(path.split('/').pop())
    const service = state.services.find((candidate) => candidate.id === id)
    if (!service) return route.fulfill(json({ success: false, error: 'not found' }, 404))
    service.level = body.level
    return route.fulfill(json({ success: true, service }))
  })
  await page.route('**/api/v1/hub/tools', (route) =>
    route.fulfill(json({ success: true, tools: tools() }))
  )
  return state
}

async function openHub(page: Page) {
  await openApp(page)
  await page.goto('/apps/hub?lang=en')
  await expect(page.getByTestId('page-hub')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
}

test.describe('@ci Hub', () => {
  test('J-HUB-1: the page loads for a person who shared nothing yet', async ({ page }) => {
    await openHub(page)

    await expect(
      page.getByTestId('hub-sharing-empty').or(page.getByTestId('hub-sharing-list'))
    ).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expect(page.getByTestId('hub-load-failed')).toHaveCount(0)
    await expect(page.getByTestId('text-hub-url-tools')).toHaveText(/\/api\/v1\/hub\/tools$/)
    await expect(page.getByTestId('text-hub-url-call')).toHaveText(/\/api\/v1\/hub\/call$/)
    await expect(page.getByTestId('text-hub-url-mcp')).toHaveText(/\/mcp$/)
    await expect(page.getByTestId('hub-preview-empty')).toBeVisible()
  })

  test('J-HUB-2: share a service, see what an app reaches, then Undo', async ({ page }) => {
    const state = await mockHubApi(page)
    await openHub(page)

    const level = page.getByTestId('hub-level-mcp-41')
    await expect(page.getByTestId('hub-service-mcp-41')).toContainText('2 tools')
    await expect(level).toHaveValue('off')
    await expect(page.getByTestId('hub-preview-empty')).toBeVisible()

    await level.selectOption('read')
    await expect(page.getByText('Wiki: Read only')).toBeVisible()
    await expect(page.getByTestId('hub-consequence-mcp-41')).toHaveText(
      'Apps can look things up. Tools that change something stay closed.'
    )
    await expect(page.getByTestId('hub-preview-tool-mcp__41__search')).toBeVisible()
    await expect(page.getByTestId('hub-preview-tool-mcp__41__edit_page')).toHaveCount(0)
    expect(state.puts).toEqual([{ path: '/api/v1/hub/sharing/mcp/41', body: { level: 'read' } }])

    await page.getByTestId('btn-notification-action').click()
    await expect(page.getByText('Wiki: Off')).toBeVisible()
    await expect(level).toHaveValue('off')
    await expect(page.getByTestId('hub-preview-empty')).toBeVisible()
    expect(state.puts[1]).toEqual({ path: '/api/v1/hub/sharing/mcp/41', body: { level: 'off' } })

    await level.selectOption('all')
    await expect(page.getByTestId('hub-preview-tool-mcp__41__edit_page')).toContainText(
      'Asks you first'
    )
  })

  test('J-HUB-3: a service that signs in with the browser session stays closed', async ({
    page,
  }) => {
    const state = await mockHubApi(page)
    await openHub(page)

    await expect(page.getByTestId('hub-service-mcp-42')).toContainText('Only in the browser')
    await expect(page.getByTestId('hub-level-mcp-42')).toBeDisabled()
    expect(state.puts).toHaveLength(0)
  })

  test('J-HUB-4: a failed load says nothing changed, and Try again recovers', async ({ page }) => {
    await mockHubApi(page, { failFirstLoad: true })
    await openHub(page)

    await expect(page.getByTestId('hub-load-failed')).toHaveText(
      'The hub could not be loaded. Nothing was changed.'
    )
    await expect(page.getByTestId('section-hub-preview')).toHaveCount(0)

    await page.getByTestId('btn-hub-retry').click()
    await expect(page.getByTestId('hub-sharing-list')).toBeVisible()
    await expect(page.getByTestId('hub-load-failed')).toHaveCount(0)
  })

  test('J-HUB-5: a key made with a hub choice carries exactly that scope', async ({ page }) => {
    await login(page, CREDENTIALS.getAdminCredentials())
    await page.goto('/apps/api?lang=en')
    await expect(page.getByTestId('section-create-key')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })

    const name = `E2E hub ${Date.now()}`
    await page.getByTestId('input-key-name').fill(name)
    // API access is preselected; clear it so the key carries the hub grant alone.
    await page.getByTestId('checkbox-scope-api').uncheck()
    await page.getByTestId('select-scope-hub').selectOption('write')

    const created = page.waitForResponse(
      (res) =>
        new URL(res.url()).pathname === '/api/v1/apikeys' && res.request().method() === 'POST'
    )
    await page.getByTestId('btn-create').click()
    const response = await created
    let keyId: number | null = null
    try {
      expect(response.ok()).toBeTruthy()
      expect(response.request().postDataJSON()).toMatchObject({ name, scopes: ['hub:write'] })
      keyId = ((await response.json()) as { api_key: { id: number } }).api_key.id

      const dialog = page.getByTestId('modal-api-key-created')
      await expect(dialog).toBeVisible()
      await dialog.getByTestId('btn-close').click()

      const row = page.getByTestId('item-api-key').filter({ hasText: name })
      await row.getByTestId('btn-delete').click()
      await page.getByTestId('btn-dialog-confirm').click()
      await expect(row).toHaveCount(0)
      keyId = null
    } finally {
      if (null !== keyId) await page.request.delete(`${getApiUrl()}/api/v1/apikeys/${keyId}`)
    }
  })
})
