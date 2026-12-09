import { test, expect, type Page } from '../test-setup'
import { login, openApp } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS } from '../config/config'

const NAV = selectors.nav
const USR = selectors.userMenu

/** Wait until the signed-in rail (Assistants) is painted. */
async function ensureNavReady(page: Page) {
  await expect(page.locator(NAV.sidebarV2Assistants)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
}

/** Open a rail section and wait for its context panel. */
async function openSection(page: Page, railItemSelector: string) {
  await page.locator(railItemSelector).click()
  const panel = page.locator(NAV.sidebarPanel)
  await expect(panel).toBeVisible({ timeout: TIMEOUTS.SHORT })
  return panel
}

const GROUP_RAIL: Record<string, string> = {
  assistants: NAV.sidebarV2Assistants,
  automations: NAV.sidebarV2Assistants,
  settings: NAV.sidebarV2Assistants,
  apps: NAV.sidebarV2Channels,
}

/** Open the rail section that owns a group and return that group's block. */
async function openManageGroup(page: Page, groupKey: string) {
  await openSection(page, GROUP_RAIL[groupKey])
  // The group follows the section route, so this waits for a navigation.
  const group = page.locator(NAV.panelGroup(groupKey))
  await expect(group).toBeVisible({ timeout: TIMEOUTS.STANDARD })
  return group
}

test.describe('Navigation: Sidebar basics (non-admin)', () => {
  test('@ci Sidebar shows Chats, Library, Assistants and Channels', async ({ page }) => {
    await test.step('Arrange: login', async () => {
      await openApp(page)
    })

    await test.step('Assert: everyday rail is Chats / Library / Assistants / Channels', async () => {
      await expect(page.locator(NAV.sidebar)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator(NAV.sidebarV2NewChat)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator(NAV.sidebarV2ChatNav)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator(NAV.sidebarV2Files)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator(NAV.sidebarV2Assistants)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator(NAV.sidebarV2Channels)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator('[data-testid="btn-sidebar-v2-nav-ai-setup"]')).toHaveCount(0)
      await expect(page.locator('[data-testid="btn-sidebar-v2-nav-manage"]')).toHaveCount(0)
    })
  })

  test('@ci Files button navigates to files page', async ({ page }) => {
    await test.step('Arrange: login', async () => {
      await openApp(page)
    })

    await test.step('Act: click Files nav button', async () => {
      await page.locator(NAV.sidebarV2Files).click()
    })

    await test.step('Assert: Files page visible', async () => {
      await expect(page.locator(selectors.files.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })
  })

  test('@ci Chats rail shows the chat list in the side panel', async ({ page }) => {
    await test.step('Arrange: login', async () => {
      await openApp(page)
    })

    await test.step('Act: click Chats nav button', async () => {
      await page.locator(NAV.sidebarV2ChatNav).click()
    })

    await test.step('Assert: chat list is in the side panel', async () => {
      await expect(page.locator(NAV.sidebarChats)).toBeVisible({ timeout: TIMEOUTS.SHORT })
    })
  })

  test('@ci New Chat button is visible and enabled', async ({ page }) => {
    await test.step('Arrange: login', async () => {
      await openApp(page)
    })

    await test.step('Assert: new chat button visible and enabled', async () => {
      await expect(page.locator(NAV.sidebarV2NewChat)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator(NAV.sidebarV2NewChat)).toBeEnabled()
    })
  })

  // Rail-label visibility (§4.1 #3) is covered by the layout guard
  // ("primary nav controls carry visible labels and meet target size" in
  // layout.spec.ts), which runs the same loop on desktop AND mobile and
  // additionally asserts tap-target size.
})

test.describe('Navigation: section panels (non-admin)', () => {
  test('@ci Assistants and Apps panels keep their pages apart', async ({ page }) => {
    await test.step('Arrange: login and wait for nav', async () => {
      await openApp(page)
      await ensureNavReady(page)
    })

    await test.step('Act+Assert: Agents lists shortcuts and automations, and AI settings in a group of its own', async () => {
      const panel = await openSection(page, NAV.sidebarV2Assistants)
      await expect(panel.locator(NAV.panelGroup('assistants'))).toBeVisible()
      await expect(panel.locator(NAV.panelGroup('automations'))).toBeVisible()
      await expect(
        panel.locator(NAV.panelGroup('settings')).locator(NAV.flyoutLinkAiModels)
      ).toBeVisible()
      await expect(
        panel.locator(NAV.panelGroup('assistants')).locator(NAV.flyoutLinkAiModels)
      ).toHaveCount(0)
      await expect(panel.locator(NAV.flyoutLinkSavedPrompts)).toBeVisible()
      await expect(panel.locator(NAV.flyoutLinkApps)).toHaveCount(0)
      await expect(panel.locator(NAV.flyoutLinkChatWidget)).toHaveCount(0)
    })

    await test.step('Act+Assert: Apps lists the directory and widgets', async () => {
      const panel = await openSection(page, NAV.sidebarV2Channels)
      await expect(panel.locator(NAV.panelGroup('apps'))).toBeVisible()
      await expect(panel.locator(NAV.flyoutLinkApps)).toBeVisible()
      await expect(panel.locator(NAV.flyoutLinkChatWidget)).toBeVisible()
      await expect(panel.locator(NAV.flyoutLinkAppsConnected)).toHaveCount(0)
      await expect(panel.locator(NAV.flyoutLinkAiModels)).toHaveCount(0)
    })
  })

  // Saved Tasks stays behind features.savedTasks (SAVEDTASKS.ENABLED); the
  // test stack seeds that flag ON.
  test('@ci Tasks live under Automations and navigate', async ({ page }) => {
    await openApp(page)
    await ensureNavReady(page)
    const automations = await openManageGroup(page, 'automations')
    await expect(automations.locator(NAV.flyoutLinkSavedTasks)).toBeVisible()
    await automations.locator(NAV.flyoutLinkSavedTasks).click()
    await expect(page).toHaveURL(/\/tasks$/, { timeout: TIMEOUTS.STANDARD })
  })

  test('@ci Apps panel opens the apps directory', async ({ page }) => {
    await openApp(page)
    await ensureNavReady(page)
    const apps = await openManageGroup(page, 'apps')
    await apps.locator(NAV.flyoutLinkApps).click()
    await expect(page.locator(selectors.apps.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
  })

  test('@ci Apps panel navigates to Chat Widget page', async ({ page }) => {
    await openApp(page)
    await ensureNavReady(page)
    const apps = await openManageGroup(page, 'apps')
    await apps.locator(NAV.flyoutLinkChatWidget).click()
    await expect(page.locator(selectors.widgets.page)).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
  })

  test('@ci Agents panel navigates to AI settings from its Settings group', async ({ page }) => {
    await openApp(page)
    await ensureNavReady(page)
    const settings = await openManageGroup(page, 'settings')
    await settings.locator(NAV.flyoutLinkAiModels).click()
    await expect(page.locator(selectors.models.page)).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
  })
})

test.describe('Navigation: Admin sidebar', () => {
  test('@ci Admin sees Admin button in sidebar', async ({ page }) => {
    await test.step('Arrange: login as admin', async () => {
      await login(page, CREDENTIALS.getAdminCredentials())
    })

    await test.step('Assert: Admin nav button visible', async () => {
      await expect(page.locator(NAV.sidebarV2Admin)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })
  })

  test('@ci Admin flyout navigates to admin dashboard', async ({ page }) => {
    await test.step('Arrange: login as admin', async () => {
      await login(page, CREDENTIALS.getAdminCredentials())
    })

    await test.step('Act: open Operate and click Overview', async () => {
      const panel = await openSection(page, NAV.sidebarV2Admin)
      await panel.locator(NAV.flyoutLinkAdminDashboard).click()
    })

    await test.step('Assert: Admin dashboard page visible', async () => {
      await expect(page.locator(selectors.pages.admin)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })

  test('@ci Non-admin does not see Admin button', async ({ page }) => {
    await test.step('Arrange: login as non-admin', async () => {
      await openApp(page)
    })

    await test.step('Assert: sidebar visible but Admin button absent', async () => {
      await expect(page.locator(NAV.sidebar)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(NAV.sidebarV2Admin)).not.toBeVisible()
    })
  })

  test('@ci Non-admin is redirected away from admin page', async ({ page }) => {
    await test.step('Arrange: login as non-admin', async () => {
      await openApp(page)
    })

    await test.step('Act: navigate directly to /admin', async () => {
      await page.goto('/admin')
    })

    await test.step('Assert: redirected away from admin and chat page visible', async () => {
      await expect(page).not.toHaveURL(/\/admin/, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(selectors.chat.textInput)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })
})

test.describe('Navigation: User menu', () => {
  test('@ci User menu shows Profile and Logout', async ({ page }) => {
    await test.step('Arrange: login', async () => {
      await openApp(page)
    })

    await test.step('Act: open user menu', async () => {
      await page.locator(USR.button).click()
    })

    await test.step('Assert: dropdown has Profile, both website links and Logout', async () => {
      const dropdown = page.locator(USR.dropdown)
      await expect(dropdown).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(dropdown.locator(USR.profileBtn)).toBeVisible()
      await expect(dropdown.locator(USR.logoutBtn)).toBeVisible()
      await expect(dropdown.locator('[data-testid="btn-sidebar-v2-website-eu"]')).toBeVisible()
      await expect(dropdown.locator('[data-testid="btn-sidebar-v2-website-tech"]')).toBeVisible()
      await expect(dropdown.locator(USR.statisticsBtn)).toHaveCount(0)
      await expect(dropdown.locator('[role="menuitem"]')).toHaveCount(4)
    })
  })

  test('@ci User menu navigates to Profile', async ({ page }) => {
    await test.step('Arrange: login and open user menu', async () => {
      await openApp(page)
      await page.locator(USR.button).click()
      await expect(page.locator(USR.dropdown)).toBeVisible({ timeout: TIMEOUTS.SHORT })
    })

    await test.step('Act: click Profile', async () => {
      await page.locator(USR.dropdown).locator(USR.profileBtn).click()
    })

    await test.step('Assert: settings page lists its sections in the sidebar', async () => {
      await expect(page).toHaveURL(/\/settings\/profile\/?$/, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(selectors.settings.page)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator(selectors.pages.profile)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator('[data-testid="link-sidebar-v2-settings-profile"]')).toBeVisible()
      await expect(
        page.locator('[data-testid="link-sidebar-v2-settings-appearance"]')
      ).toBeVisible()
      await expect(page.locator('[data-testid="link-sidebar-v2-statistics"]')).toBeVisible()
      await expect(page.locator('[data-testid="nav-settings-sections"]')).toHaveCount(0)
    })
  })
})
