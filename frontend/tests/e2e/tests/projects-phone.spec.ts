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
  /** With the board off a project opens on its files, not on its chat. */
  let board = false

  test.beforeEach(async ({ page, request, credentials }) => {
    test.skip(!isMobileViewport(page), 'the menu exists only on phone chrome')
    const headers = await getAuthHeaders(request, credentials)
    const list = await request.get(`${getApiUrl()}/api/v1/projects`, { headers })
    test.skip(!list.ok(), 'projects are off on this stack')
    board = ((await list.json()) as { board: boolean }).board
  })

  test('J-PJ-18: a project is made in the menu, opens on its chat and is found there again', async ({
    page,
  }) => {
    test.skip(!board, 'the board is off on this stack')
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

  test('many projects leave the chats in reach: the first three, then "Show all"', async ({
    page,
    request,
    credentials,
  }) => {
    const headers = await getAuthHeaders(request, credentials)
    const projects = `${getApiUrl()}/api/v1/projects`
    const made: string[] = []
    try {
      // The newest five of the account: which three come first is the server's order.
      for (const label of ['One', 'Two', 'Three', 'Four', 'Five']) {
        const created = await request.post(projects, {
          headers,
          data: { name: `${label} ${Date.now()}` },
        })
        expect(created.ok()).toBeTruthy()
        made.push(((await created.json()) as { project: { id: string } }).project.id)
      }
      await openApp(page)
      let menu = await openMenu(page)
      const showAll = () => menu.locator(PROJECTS.sidebarShowAll)
      const listed = async () => {
        const ids: string[] = []
        for (const id of made) {
          if (await menu.getByTestId(`link-sidebar-project-${id}`).count()) ids.push(id)
        }
        return ids
      }

      await test.step('Assert: three of them are listed, and the chats start on the screen', async () => {
        await expect(showAll()).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(showAll()).toHaveAttribute('aria-expanded', 'false')
        await expect(showAll()).toContainText(/\d+/)
        expect(await listed()).toHaveLength(3)
        const box = await showAll().boundingBox()
        expect(box!.height).toBeGreaterThanOrEqual(MIN_TARGET_PX)
        const chats = await menu.locator(NAV.mobileHistorySection).boundingBox()
        expect(chats!.y).toBeLessThan(page.viewportSize()!.height)
      })

      await test.step('Act and assert: "Show all" lists every one of them', async () => {
        await showAll().click()
        await expect(showAll()).toHaveAttribute('aria-expanded', 'true')
        expect(await listed()).toHaveLength(5)
      })

      const waiting =
        await test.step('Assert: the menu opens on the first three again', async () => {
          await page.locator(NAV.mobileDrawerToggle).click()
          await menuClosed(page)
          menu = await openMenu(page)
          await expect(showAll()).toHaveAttribute('aria-expanded', 'false')
          const first = await listed()
          expect(first).toHaveLength(3)
          return made.filter((id) => !first.includes(id))
        })

      await test.step('Assert: a pinned project is never behind "Show all"', async () => {
        const pinned = await request.patch(`${projects}/${waiting[0]}`, {
          headers,
          data: { pinned: true },
        })
        expect(pinned.ok()).toBeTruthy()
        await page.reload()
        menu = await openMenu(page)
        await expect(menu.getByTestId(`link-sidebar-project-${waiting[0]}`)).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(showAll()).toHaveAttribute('aria-expanded', 'false')
      })
    } finally {
      for (const id of made) await request.delete(`${projects}/${id}?chats=delete`, { headers })
    }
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

      // Two lines of the name, so "… 2027" and "… 2028" can be told apart; then it is cut.
      const text = link.locator(PROJECTS.sidebarRowName)
      const lines = await text.evaluate((el) => {
        const lineHeight = parseFloat(getComputedStyle(el).lineHeight)
        return {
          shown: Math.round(el.clientHeight / lineHeight),
          cut: el.scrollHeight > el.clientHeight,
        }
      })
      expect(lines).toEqual({ shown: 2, cut: true })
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
