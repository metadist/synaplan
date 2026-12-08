import { test, expect, type Page } from '../test-setup'
import { login, loginViaApi, openApp } from '../helpers/auth'
import { registerFreshUser } from '../helpers/billing'
import { selectors } from '../helpers/selectors'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/**
 * A switch an administrator sets for one group reaches that group's members
 * in the browser: People › Policies saves the policy, the member's runtime
 * config follows it, and the navigation entry and the page disappear and come
 * back. Only a fresh member in a fresh group is affected, so the other specs
 * in the parallel run keep the instance switch as it is.
 *
 * AdminSwitchReachesMembersTest covers every policy key over HTTP; this walks
 * one of them through both screens.
 */

const NAV = selectors.nav
const POLICY = 'SAVEDTASKS_ENABLED'

async function setSavedTasksForGroup(page: Page, groupId: number, mode: 'on' | 'off') {
  // The tab selects the first group on mount and loads its policies; when
  // that is not this group, choosing it loads them. Listen before either.
  const loaded = page.waitForResponse(
    (res) =>
      res.request().method() === 'GET' &&
      new URL(res.url()).pathname === `/api/v1/admin/groups/${groupId}/config` &&
      res.ok(),
    { timeout: TIMEOUTS.VERY_LONG }
  )
  await page.goto('/admin/people?tab=policies')
  await expect(page.locator(selectors.people.sectionPolicies)).toBeVisible({
    timeout: TIMEOUTS.STANDARD,
  })
  await page.locator(selectors.people.selectPolicyGroup).selectOption(String(groupId))
  await loaded

  const feature = page
    .locator(selectors.people.sectionPolicyFeatures)
    .locator(selectors.people.selectPolicyFeature(POLICY))
  await feature.selectOption(mode)

  const saved = page.waitForResponse(
    (res) =>
      res.request().method() === 'PUT' &&
      new URL(res.url()).pathname === `/api/v1/admin/groups/${groupId}/config`,
    { timeout: TIMEOUTS.STANDARD }
  )
  await page.locator(selectors.people.btnSavePolicies).click()
  expect((await saved).ok()).toBeTruthy()
  await expect(feature).toHaveValue(mode)
}

async function openAssistantsPanel(page: Page) {
  await openApp(page)
  await page.locator(NAV.sidebarV2Assistants).click()
  const panel = page.locator(NAV.sidebarPanel)
  // AI settings is always listed, so the panel has rendered its entries.
  await expect(panel.locator(NAV.flyoutLinkAiModels)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
  return panel
}

test.describe('@ci Group policy reaches its members', () => {
  let groupId: number | undefined
  let disposeMember: (() => Promise<void>) | undefined

  test.afterEach(async ({ request }) => {
    if (groupId !== undefined) {
      const cookie = await loginViaApi(request, CREDENTIALS.getAdminCredentials())
      await request.delete(`${getApiUrl()}/api/v1/admin/groups/${groupId}`, {
        headers: { Cookie: cookie },
      })
      groupId = undefined
    }
    await disposeMember?.()
    disposeMember = undefined
  })

  test('turning Saved Tasks off for a group hides Tasks from its member until it is on again', async ({
    page,
    request,
  }) => {
    // Four sign-ins and two policy saves on a shared CI stack.
    test.slow()
    const admin = CREDENTIALS.getAdminCredentials()
    const adminCookie = await loginViaApi(request, admin)
    const api = getApiUrl()
    const headers = { Cookie: adminCookie, 'Content-Type': 'application/json' }

    const runtime = await request.get(`${api}/api/v1/config/runtime`, { headers })
    expect(runtime.ok()).toBeTruthy()
    const features = ((await runtime.json()) as { features?: Record<string, boolean> }).features
    // The test stack seeds groups and group policies on. A dev stack where an
    // admin turned them off skips; CI fails instead of skipping silently.
    test.skip(
      !process.env.CI && features?.iamPolicies !== true,
      'IAM group policies are off on this dev stack'
    )
    expect(features?.iamPolicies, 'groups and group policies must be on').toBe(true)
    expect(features?.savedTasks, 'the instance switch must be on for this test').toBe(true)

    const member = await registerFreshUser()
    disposeMember = member.dispose

    await test.step('Arrange: a fresh group with a fresh member', async () => {
      const users = await request.get(
        `${api}/api/v1/admin/users?search=${encodeURIComponent(member.credentials.user)}`,
        { headers }
      )
      expect(users.ok()).toBeTruthy()
      const memberId = (
        (await users.json()) as { users?: { id: number; email: string }[] }
      ).users?.find((u) => u.email === member.credentials.user)?.id
      expect(memberId, 'the fresh member must be listed').toBeTruthy()

      const created = await request.post(`${api}/api/v1/admin/groups`, {
        headers,
        data: { name: `E2E policy ${Date.now()}`, description: '' },
      })
      expect(created.ok()).toBeTruthy()
      groupId = ((await created.json()) as { group?: { id: number } }).group?.id
      expect(groupId, 'the new group must return an id').toBeTruthy()

      const joined = await request.put(
        `${api}/api/v1/admin/groups/${groupId}/members/${memberId}`,
        {
          headers,
          data: { role: 'member' },
        }
      )
      expect(joined.ok()).toBeTruthy()
    })

    await test.step('Act: the admin turns Saved Tasks off for the group', async () => {
      await login(page, admin)
      await setSavedTasksForGroup(page, groupId!, 'off')
    })

    await test.step('Assert: the member has no Tasks entry and no Tasks page', async () => {
      await login(page, member.credentials)
      const panel = await openAssistantsPanel(page)
      await expect(panel.locator(NAV.flyoutLinkSavedTasks)).toHaveCount(0)
      await page.goto('/tasks')
      await expect(page.locator(selectors.pages.notFound)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator(selectors.savedTasks.page)).toHaveCount(0)
    })

    await test.step('Act: the admin turns Saved Tasks on for the group', async () => {
      await login(page, admin)
      await setSavedTasksForGroup(page, groupId!, 'on')
    })

    await test.step('Assert: the member finds Tasks again', async () => {
      await login(page, member.credentials)
      const panel = await openAssistantsPanel(page)
      await panel.locator(NAV.flyoutLinkSavedTasks).click()
      await expect(page).toHaveURL(/\/tasks$/, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(selectors.savedTasks.page)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })
})
