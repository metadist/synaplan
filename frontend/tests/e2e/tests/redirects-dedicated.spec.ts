/**
 * Transitional-redirect watchdog, second half: the legacy bookmarks whose
 * successor needs an admin session or arms a chat tool. The plain
 * old path → new path table is redirects.spec.ts; see its header for the
 * rules both files follow.
 */
import { test, expect } from '../test-setup'
import { login, openApp } from '../helpers/auth'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS } from '../config/config'
import { isModuleConfigured } from '../helpers/features'

test.describe('Redirects: legacy URLs with a dedicated successor (§4.6)', () => {
  test('@ci /ai/summarizer arms Summarize a document in chat', async ({ page }) => {
    await openApp(page)
    await page.goto('/ai/summarizer', { waitUntil: 'commit' })
    await expect(page.locator('[data-testid="summarize-options"]')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expect
      .poll(
        () => {
          const url = new URL(page.url())
          return url.pathname === '/' && !url.searchParams.has('tool')
        },
        { timeout: TIMEOUTS.STANDARD }
      )
      .toBe(true)
  })

  test('@ci /tools/doc-summary arms Summarize a document in chat', async ({ page }) => {
    await openApp(page)
    await page.goto('/tools/doc-summary', { waitUntil: 'commit' })
    await expect(page.locator('[data-testid="summarize-options"]')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expect
      .poll(
        () => {
          const url = new URL(page.url())
          return url.pathname === '/' && !url.searchParams.has('tool')
        },
        { timeout: TIMEOUTS.STANDARD }
      )
      .toBe(true)
  })

  test('@ci /ai/providers/higgsfield lands on its app page', async ({ page }) => {
    await openApp(page)
    test.skip(
      !(await isModuleConfigured(page.request, 'higgsfield')),
      'Higgsfield is off: the app and its page are absent'
    )
    await page.goto('/ai/providers/higgsfield', { waitUntil: 'commit' })
    await expect(page).toHaveURL(/\/apps\/higgsfield$/, {
      timeout: TIMEOUTS.STANDARD,
    })
  })

  test('@ci /statistics#chats lands on All chats', async ({ page }) => {
    await openApp(page)
    await page.goto('/statistics#chats', { waitUntil: 'commit' })
    await expect(page, '/statistics#chats should land on /chats').toHaveURL(/\/chats$/, {
      timeout: TIMEOUTS.STANDARD,
    })
  })

  // `/admin` is admin-only; the worker storageState is a regular user, so this
  // bookmark cannot be a row of the loop in redirects.spec.ts (that user is
  // sent home).
  test('@ci /admin?tab=users lands on People for an admin', async ({ page }) => {
    await login(page, CREDENTIALS.getAdminCredentials())
    await page.goto('/admin?tab=users', { waitUntil: 'commit' })
    await expect(page, '/admin?tab=users should land on /admin/people').toHaveURL(
      /\/admin\/people$/,
      { timeout: TIMEOUTS.STANDARD }
    )
  })

  // Operate is grouped by topic: every bookmark from the old layout lands on
  // the page and tab that now shows the same thing.
  test('@ci Operate bookmarks land on their topic page', async ({ page }) => {
    test.setTimeout(90_000)
    await login(page, CREDENTIALS.getAdminCredentials())

    const operateRedirects: Array<[string, RegExp]> = [
      ['/admin/model-status', /\/admin\/setup\?tab=health$/],
      ['/admin?tab=prompts', /\/admin\/setup\?tab=prompts$/],
      ['/admin?tab=moderation', /\/admin\/people\?tab=moderation$/],
      ['/admin/setup?tab=models', /\/admin\/setup\?tab=providers$/],
      ['/admin/setup?tab=extraction', /\/admin\/setup\?tab=documents$/],
      ['/admin/setup?tab=rerank', /\/admin\/setup\?tab=search$/],
      ['/admin/setup?tab=web-search', /\/admin\/config\?tab=web_search$/],
      ['/admin/config?tab=vectordb', /\/admin\/setup\?tab=search$/],
      [
        '/admin/config?tab=processing&section=docling',
        /\/admin\/setup\?tab=documents&section=docling$/,
      ],
      [
        '/admin/config?tab=processing&section=compute',
        /\/admin\/config\?tab=tools&section=compute$/,
      ],
      ['/ai/routing', /\/admin\/setup\?tab=behavior$/],
      ['/ai/models?tab=runs', /\/admin\/setup\?tab=catalog$/],
      ['/files/vectors', /\/admin\/vectors$/],
    ]

    for (const [oldPath, expected] of operateRedirects) {
      await test.step(`${oldPath} → ${expected}`, async () => {
        await page.goto(oldPath, { waitUntil: 'commit' })
        await expect(page, `${oldPath} should land on ${expected}`).toHaveURL(expected, {
          timeout: TIMEOUTS.STANDARD,
        })
      })
    }
  })
})
