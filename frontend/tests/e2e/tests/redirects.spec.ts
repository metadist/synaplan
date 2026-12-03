/**
 * Transitional-redirect watchdog — §4.6 of the navigation IA cleanup,
 * Sprint A of 20260914-navigation-consolidation and the 2026-10 UX overhaul
 * (_devextras/planning/20261009-ux-overhaul).
 *
 * Every legacy path must land on its canonical successor (bookmarks, docs,
 * support articles). The redirects stay for at least 2 releases; when they
 * are removed this spec is the tripwire that forces a conscious decision.
 *
 * A moved route adds a row in the same PR that retires the old path.
 *
 * Successors that need an admin session or arm a chat tool are dedicated
 * tests in redirects-dedicated.spec.ts, not rows of the path-equality loop.
 * They sit in their own file so the two halves can run in different workers.
 */
import { test, expect } from '../test-setup'
import { openApp } from '../helpers/auth'
import { TIMEOUTS } from '../config/config'

const TOPICS = '/ai/models?tab=topics'

/** old path → canonical path for a regular user */
const redirects: Array<[string, string]> = [
  ['/rag', '/files/search'],
  ['/config', '/apps'],
  ['/config/inbound', '/apps'],
  ['/config/ai-models', '/ai/models'],
  ['/config/task-prompts', TOPICS],
  ['/config/sorting-prompt', '/ai/models'],
  ['/config/api-keys', '/apps/api'],
  ['/config/api-documentation', '/apps/api/docs'],
  ['/tools', '/apps'],
  ['/tools/chat-widget', '/channels/widgets'],
  ['/tools/chat-widget/live-support', '/channels/widgets?tab=conversations'],
  ['/tools/chat-widget/42', '/channels/widgets/42'],
  ['/tools/chat-widget/42/chats', '/channels/widgets/42/chats'],
  ['/channels', '/apps'],
  ['/channels/connections', '/apps/connected'],
  ['/channels/platform-links', '/apps/connected'],
  ['/channels/api', '/apps/api'],
  ['/channels/api/docs', '/apps/api/docs'],
  ['/ai/instructions', TOPICS],
  ['/ai/task-prompts', TOPICS],
  ['/ai/routing', '/ai/models'],
]

const endsWith = (path: string): RegExp =>
  new RegExp(`${path.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&')}$`)

test.describe('Redirects: legacy URLs land on canonical paths (§4.6)', () => {
  test('@ci every legacy path redirects to its successor', async ({ page }) => {
    // About twenty full page boots in one test: every legacy bookmark reloads
    // the whole SPA (~4s in CI), so the loop needs ~95s end to end — past the
    // 60s default, which killed healthy runs mid-boot on whatever row was last
    // (blank page, legacy URL, "Test timeout exceeded"). A genuinely broken
    // redirect still fails fast: each row below asserts on its own STANDARD
    // budget, so only the sum gets headroom here.
    test.setTimeout(180_000)
    await openApp(page)

    for (const [oldPath, newPath] of redirects) {
      await test.step(`${oldPath} → ${newPath}`, async () => {
        // Resolve on document commit, not `load`: the app boots and immediately
        // redirects to the canonical path, which aborts a `load`-gated goto
        // (NS_BINDING_ABORTED on firefox). toHaveURL below is the real assertion.
        await page.goto(oldPath, { waitUntil: 'commit' })
        await expect(page, `${oldPath} should land on ${newPath}`).toHaveURL(endsWith(newPath), {
          timeout: TIMEOUTS.STANDARD,
        })
      })
    }
  })

  test('@ci redirect preserves the query string', async ({ page }) => {
    await openApp(page)
    // A topic bookmark keeps the topic it pointed at.
    await page.goto('/ai/task-prompts?topic=mail', { waitUntil: 'commit' })
    await expect(page).toHaveURL(/\/ai\/models\?topic=mail&tab=topics$/, {
      timeout: TIMEOUTS.STANDARD,
    })
  })
})
