/**
 * Layer 3 of the UI guard — visual snapshots, HARD-CAPPED (≤ 10 shots; see
 * planning doc §5.2). CI-only: baselines are generated on the ubuntu runner
 * via the "Update visual baselines" workflow dispatch and committed via PR —
 * never from a laptop (font rendering differs, local baselines go red).
 *
 * Runs ONLY in the `chromium-visual` project (grep @visual); the regular
 * desktop/mobile projects grep-invert it. A snapshot diff is reviewed like
 * code — never blind-approved.
 */
import type { APIRequestContext } from '@playwright/test'
import { test, expect, type Page } from '../test-setup'
import { getAuthHeaders, openApp } from '../helpers/auth'
import { withNewProject } from '../helpers/projects'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS, getApiUrl } from '../config/config'

const NAV = selectors.nav
const PROJECTS = selectors.projects

/** An icon that is gone moves about 20 pixels, another word about 40; an unchanged page moves none. */
const SNAPSHOT_OPTS = { animations: 'disabled' as const, maxDiffPixels: 10 }

async function ensureAdvancedMode(page: Page) {
  await page.evaluate(() => localStorage.setItem('app_mode', 'advanced'))
  await page.reload()
  await expect(page.locator(selectors.chat.textInput)).toBeVisible({
    timeout: TIMEOUTS.STANDARD,
  })
}

test.describe('@visual UI guard — capped snapshots', () => {
  test('sidebar rail — light and dark', async ({ page }) => {
    // The app is light until it is told to follow the system.
    await page.addInitScript(() => localStorage.setItem('theme', 'system'))
    await openApp(page)
    await ensureAdvancedMode(page)
    const rail = page.locator(NAV.sidebar)
    await expect(rail).toBeVisible({ timeout: TIMEOUTS.SHORT })

    // The account is a new one in every run, and the version moves with every release.
    const mask = [page.locator(selectors.userMenu.button), page.locator(NAV.sidebarVersion)]

    await expect(rail).toHaveScreenshot('rail-light.png', { ...SNAPSHOT_OPTS, mask })

    await page.emulateMedia({ colorScheme: 'dark' })
    await expect(page.locator('html')).toHaveClass(/\bdark\b/)
    await expect(rail).toHaveScreenshot('rail-dark.png', { ...SNAPSHOT_OPTS, mask })
    await page.emulateMedia({ colorScheme: 'light' })
  })

  test('chat-input "+" menu', async ({ page }) => {
    await openApp(page)
    await ensureAdvancedMode(page)
    const toggle = page.locator(selectors.chat.plusToggle)
    await expect(toggle).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await toggle.click()
    const panel = page.locator(selectors.chat.plusPanel)
    await expect(panel).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expect(panel).toHaveScreenshot('chat-input-plus-menu.png', SNAPSHOT_OPTS)
  })

  test('files page header (upload form card)', async ({ page }) => {
    await openApp(page)
    await page.goto('/files')
    const uploadForm = page.locator(selectors.files.uploadForm)
    await expect(uploadForm).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expect(uploadForm).toHaveScreenshot('files-upload-form.png', SNAPSHOT_OPTS)
  })

  test('assistants panel', async ({ page }) => {
    await openApp(page)
    await page.locator(NAV.sidebarV2Assistants).click()
    const panel = page.locator(NAV.sidebarPanel)
    await expect(panel).toBeVisible({ timeout: TIMEOUTS.SHORT })
    const mask = [page.locator(selectors.userMenu.button)]
    await expect(panel).toHaveScreenshot('assistants-panel.png', { ...SNAPSHOT_OPTS, mask })
  })
})

/**
 * The project page. What it shows depends on the day and on the reader's time
 * zone, so both are fixed. Only a model proposes and writes the status, and
 * this stack has none: those parts are laid over what the server answers.
 */
const TODAY = new Date('2026-12-07T09:30:00+01:00')

const OFFER = { state: 'proposed', sourceKind: 'file', sourceFile: { id: 1, name: 'Offer.pdf' } }

/** What the filled project holds, and what is laid over it. */
const PLAN: { row: Record<string, unknown> & { title: string }; over?: object }[] = [
  {
    row: {
      kind: 'task',
      title: 'Ask for the window offer',
      dueAt: '2026-12-04',
      contact: 'Window maker',
      waiting: true,
    },
  },
  { row: { kind: 'task', title: 'Send the floor plan', dueAt: '2026-12-07T15:00:00+01:00' } },
  { row: { kind: 'task', title: 'Choose the tiles', detail: 'Light grey, for the bathroom.' } },
  { row: { kind: 'task', title: 'Measure the kitchen' }, over: { state: 'done' } },
  {
    row: { kind: 'task', title: 'Book the electrician' },
    over: { proposedChange: { state: 'done' } },
  },
  { row: { kind: 'task', title: 'Pay the deposit', dueAt: '2026-12-14' }, over: OFFER },
  { row: { kind: 'cost', title: 'Deposit', amount: '1200' }, over: OFFER },
  {
    row: {
      kind: 'date',
      title: 'Plumber visit',
      startAt: '2026-12-09T08:00:00+01:00',
      endAt: '2026-12-09T10:00:00+01:00',
    },
  },
  {
    row: {
      kind: 'date',
      title: 'Rubbish collection',
      startAt: '2026-12-10',
      rrule: 'FREQ=WEEKLY',
    },
  },
  { row: { kind: 'date', title: 'Handover of the keys', startAt: '2027-01-15' } },
  { row: { kind: 'cost', title: 'Kitchen sink', amount: '249.90' } },
  { row: { kind: 'cost', title: 'New windows', amount: '8400', estimated: true } },
  {
    row: {
      kind: 'decision',
      title: 'Oak floor in the hall',
      detail: 'Goes with the underfloor heating.',
    },
  },
]

test.describe('@visual project page — capped snapshots', () => {
  test.use({ timezoneId: 'Europe/Berlin' })

  /** The chat has its own tests. Here only its place counts. */
  const chatMasked = (page: Page) => ({ ...SNAPSHOT_OPTS, mask: [page.locator(PROJECTS.chatArea)] })

  test.beforeEach(async ({ page }) => {
    await page.clock.setFixedTime(TODAY)
  })

  test('new', async ({ page, request, credentials }) => {
    await withNewProject(request, credentials, 'New kitchen', async (projectId) => {
      await page.goto(`/projects/${projectId}`)
      await expect(page.locator(PROJECTS.filesEmpty)).toBeVisible({ timeout: TIMEOUTS.VERY_LONG })
      await expect(page.locator(PROJECTS.chatArea)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(PROJECTS.page)).toHaveScreenshot(
        'project-new.png',
        chatMasked(page)
      )
    })
  })

  test('filled, in two panes and on a phone', async ({ page, request, credentials }) => {
    await withNewProject(request, credentials, 'New kitchen', async (projectId) => {
      await fill(page, request, credentials, projectId)

      await test.step('two panes', async () => {
        // As high as the plan is long, so every card is in the picture.
        await page.setViewportSize({ width: 1280, height: 1400 })
        await page.goto(`/projects/${projectId}`)
        await overviewRead(page)
        await expect(page.locator(PROJECTS.chatArea)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(page.locator(PROJECTS.page)).toHaveScreenshot(
          'project-filled.png',
          chatMasked(page)
        )
      })

      await test.step('phone', async () => {
        await page.setViewportSize({ width: 375, height: 1550 })
        await page.goto(`/projects/${projectId}?tab=overview`)
        await overviewRead(page)
        await expect(page.locator(PROJECTS.page)).toHaveScreenshot(
          'project-phone.png',
          SNAPSHOT_OPTS
        )
      })
    })
  })

  async function overviewRead(page: Page): Promise<void> {
    await expect(page.locator(PROJECTS.overviewStatus)).toBeVisible({ timeout: TIMEOUTS.VERY_LONG })
    await expect(page.locator(PROJECTS.boardItem)).toHaveCount(12, { timeout: TIMEOUTS.STANDARD })
  }

  /** Puts the plan on the board and lays over it what only a model or the day can set. */
  async function fill(
    page: Page,
    request: APIRequestContext,
    credentials: Parameters<typeof getAuthHeaders>[1],
    projectId: string
  ): Promise<void> {
    const headers = await getAuthHeaders(request, credentials)
    const project = `${getApiUrl()}/api/v1/projects/${projectId}`
    const priced = await request.patch(project, { headers, data: { currency: 'EUR' } })
    expect(priced.ok()).toBeTruthy()

    const ids = new Map<string, string>()
    for (const { row } of PLAN) {
      const added = await request.post(`${project}/items`, { headers, data: row })
      expect(added.ok(), `${row.title}: ${await added.text()}`).toBeTruthy()
      ids.set(row.title, ((await added.json()) as { item: { id: string } }).item.id)
    }

    await page.route(`**/api/v1/projects/${projectId}/items*`, async (route) => {
      const response = await route.fetch()
      const list = (await response.json()) as { items: { title: string }[] }
      const items = list.items.map((item) => ({
        ...item,
        createdAt: '2026-12-02T10:00:00+00:00',
        ...PLAN.find(({ row }) => row.title === item.title)?.over,
      }))
      await route.fulfill({ response, json: { ...list, items } })
    })
    await page.route(`**/api/v1/projects/${projectId}/board`, async (route) => {
      const response = await route.fetch()
      const named = (title: string, words: string) => `[[item:${ids.get(title)}|${words}]]`
      const statusText =
        `[[lang:en]]The ${named('Ask for the window offer', 'window offer')} has been open ` +
        `[[since:2026-12-04]]. Next is the ${named('Plumber visit', 'plumber')}, ` +
        `[[on:2026-12-09T07:00:00Z]].`
      const written = { statusText, statusAt: '2026-12-07T07:05:00+00:00' }
      await route.fulfill({ response, json: { ...(await response.json()), ...written } })
    })
  }
})
