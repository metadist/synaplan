/**
 * Projects in the phone menu: made there, opened there, taken apart there.
 * Runs in the `chromium-mobile` project (@layout); a computer has the section
 * in its sidebar (projects.spec.ts).
 */
import { test, expect, type Page } from '../test-setup'
import { openApp, getAuthHeaders } from '../helpers/auth'
import {
  MIN_TARGET_PX,
  NAV,
  axeIn,
  expectInsideViewport,
  expectNoHorizontalOverflow,
  isMobileViewport,
  paintTheme,
} from '../helpers/layout'
import { withNewProject } from '../helpers/projects'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS, getApiUrl } from '../config/config'

const PROJECTS = selectors.projects
const DIALOG = selectors.dialog

async function openMenu(page: Page) {
  await page.locator(NAV.mobileDrawerToggle).click()
  const menu = page.locator(NAV.mobileDrawer)
  await expect(menu).not.toHaveAttribute('inert', { timeout: TIMEOUTS.SHORT })
  return menu
}

const menuClosed = (page: Page) =>
  expect(page.locator(NAV.mobileDrawer)).toHaveAttribute('inert', '', { timeout: TIMEOUTS.SHORT })

test.describe('@ci @layout Projects on a phone', () => {
  test.beforeEach(async ({ page, request, credentials }) => {
    test.skip(!isMobileViewport(page), 'the menu exists only on phone chrome')
    const headers = await getAuthHeaders(request, credentials)
    const list = await request.get(`${getApiUrl()}/api/v1/projects`, { headers })
    const on = list.ok() && ((await list.json()) as { board: boolean }).board
    test.skip(!on, 'projects or their board are off on this stack')
  })

  test('J-PJ-18: a project is made in the menu, opens on its chat and is found there again', async ({
    page,
  }) => {
    const name = `Garden ${Date.now()}`
    const row = page.locator(NAV.mobileDrawer).locator(PROJECTS.sidebarList).locator('li')

    await test.step('Act: make a project from the menu', async () => {
      await openApp(page)
      const menu = await openMenu(page)
      await menu.locator(PROJECTS.sidebarNew).click()
      await page.locator(DIALOG.promptInput).fill(name)
      await page.locator(DIALOG.confirmBtn).click()
    })

    await test.step('Assert: it is open on its chat and the menu is closed', async () => {
      await expect(page.locator(PROJECTS.name)).toHaveText(name, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(PROJECTS.tabChat)).toHaveAttribute('aria-selected', 'true')
      await menuClosed(page)
    })

    await test.step('Act: leave it and open it from the menu', async () => {
      await page.goBack()
      await expect(page.locator(PROJECTS.page)).toHaveCount(0)
      await openMenu(page)
      await row.filter({ hasText: name }).getByRole('link').click()
    })

    await test.step('Assert: the project is on its chat, and a second tap closes the menu', async () => {
      await expect(page.locator(PROJECTS.name)).toHaveText(name, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(PROJECTS.tabChat)).toHaveAttribute('aria-selected', 'true')
      await menuClosed(page)
      await openMenu(page)
      await row.filter({ hasText: name }).getByRole('link').click()
      await menuClosed(page)
    })

    await test.step('Act: delete it from its menu', async () => {
      await openMenu(page)
      await row.filter({ hasText: name }).locator(PROJECTS.sidebarRowMenu).click()
      await page.locator(PROJECTS.sidebarRowDelete).click()
      await page.locator(DIALOG.confirmBtn).click()
    })

    await test.step('Assert: its page is left and the menu no longer lists it', async () => {
      await expect(page.locator(PROJECTS.page)).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })
      await openMenu(page)
      await expect(row.filter({ hasText: name })).toHaveCount(0)
    })
  })

  test('at 320 px a long name ends before finger-sized buttons, and the menu of a row fits', async ({
    page,
    request,
    credentials,
  }) => {
    const name = `Renovation of the old farmhouse behind the mill ${Date.now()}`
    await withNewProject(request, credentials, name, async (projectId) => {
      await page.setViewportSize({ width: 320, height: 640 })
      await openApp(page)
      const menu = await openMenu(page)
      const row = menu
        .locator('li')
        .filter({ has: page.getByTestId(`link-sidebar-project-${projectId}`) })
      const link = row.getByRole('link')
      await expect(link).toBeVisible({ timeout: TIMEOUTS.STANDARD })

      const text = link.locator('span')
      expect(await text.evaluate((el) => el.scrollWidth > el.clientWidth)).toBe(true)
      const textBox = await text.boundingBox()
      const pinBox = await row.locator(PROJECTS.sidebarRowPin).boundingBox()
      expect(textBox!.x + textBox!.width).toBeLessThanOrEqual(pinBox!.x + 1)

      for (const target of [
        menu.locator(PROJECTS.sidebarToggle),
        menu.locator(PROJECTS.sidebarNew),
        link,
        row.locator(PROJECTS.sidebarRowPin),
        row.locator(PROJECTS.sidebarRowMenu),
      ]) {
        const box = await target.boundingBox()
        expect(box!.height).toBeGreaterThanOrEqual(MIN_TARGET_PX)
        expect(box!.width).toBeGreaterThanOrEqual(MIN_TARGET_PX)
      }
      await expectNoHorizontalOverflow(page, 'phone menu with projects @320px')

      for (const mode of ['light', 'dark'] as const) {
        await paintTheme(page, mode)
        await axeIn(page, `${NAV.mobileDrawer} ${PROJECTS.sidebarSection}`, `projects ${mode}`)
      }

      await row.locator(PROJECTS.sidebarRowMenu).click()
      await expectInsideViewport(page, '#app [role="menu"]', 'menu of a project @320px')
      const entry = await page.locator(PROJECTS.sidebarRowDelete).boundingBox()
      expect(entry!.height).toBeGreaterThanOrEqual(MIN_TARGET_PX)
    })
  })
})
