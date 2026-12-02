/**
 * Layout UI guard, layer 2: axe-core a11y/contrast scans. Layer 1, the
 * geometry contracts, is layout.spec.ts.
 *
 * REPORT-ONLY in phase 0.5 (staged rollout per
 * _devextras/planning/20260611-navigation-ia-cleanup.md §5.2: findings are
 * triaged and fixed in phases 1–2, then the scan flips to blocking per
 * surface).
 *
 * Runs in the desktop `chromium` project (via @ci) AND the `chromium-mobile`
 * project (via @layout).
 */
import { test, expect, LOGGED_OUT } from '../test-setup'
import { openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import {
  NAV,
  CHAT,
  isMobileViewport,
  axeIn,
  paintTheme,
  axeBlocking,
  axeReportOnly,
} from '../helpers/layout'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS } from '../config/config'

test.describe('@ci @layout UI guard — axe scans (report-only, phase 0.5)', () => {
  test.describe('signed out', () => {
    test.use(LOGGED_OUT)

    test('login page — light and dark', async ({ page }) => {
      await page.goto('/login')
      await expect(page.locator(selectors.login.submit)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await axeReportOnly(page, 'login', 'light')
      await axeReportOnly(page, 'login', 'dark')
    })
  })

  test('chat and files — light and dark', async ({ page }) => {
    await openApp(page)
    await axeReportOnly(page, 'chat', 'light')
    await axeReportOnly(page, 'chat', 'dark')

    await page.goto('/files')
    await expect(page.locator(selectors.files.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await axeReportOnly(page, 'files', 'light')
    await axeReportOnly(page, 'files', 'dark')
  })

  test('login, empty chat and Manage panel — axe blocking', async ({ page }) => {
    await openApp(page)
    await expect(page.locator(CHAT.textInput)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    if (!isMobileViewport(page)) {
      // openApp reopens the worker account's last chat, which earlier tests
      // filled; the empty-chat scan needs a chat that is actually empty.
      await new ChatHelper(page).startNewChat()
      await axeBlocking(page, 'empty-chat')
      await page.locator(NAV.sidebarV2Assistants).click()
      await expect(page.locator(NAV.panelGroup('assistants'))).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      // The click hides the rail tooltip, but the leave transition keeps the
      // node mounted for a frame. axe folds that opacity into color-contrast,
      // so scan only once the node is gone.
      await expect(page.locator(NAV.sidebarRailTooltip)).toHaveCount(0, {
        timeout: TIMEOUTS.SHORT,
      })
      await axeBlocking(page, 'manage-panel')
    }
  })

  test.describe('signed out axe blocking', () => {
    test.use(LOGGED_OUT)

    test('login page — axe blocking', async ({ page }) => {
      await page.goto('/login')
      await expect(page.locator(selectors.login.submit)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await axeBlocking(page, 'login')
    })
  })

  test('a sent message keeps its edit controls readable in light and dark', async ({ page }) => {
    test.skip(
      isMobileViewport(page),
      'Phone chrome hides the desktop rail. The contrast scan runs on desktop.'
    )
    await openApp(page)
    await expect(page.locator(CHAT.textInput)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    const chat = new ChatHelper(page)
    await chat.startNewChat()
    const previous = await chat.sendMessage('Hello from the contrast check')
    await chat.waitForAnswer(previous, true)
    // Edit is shown once the message is stored. The optimistic row has no id.
    await page.reload()
    await expect(page.locator(CHAT.textInput)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    const edit = page.getByTestId('btn-message-edit').last()
    await expect(edit).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    await paintTheme(page, 'light')
    await axeIn(page, '[data-testid="user-message-bubble"]', 'user-message-light')
    await paintTheme(page, 'dark')
    await axeIn(page, '[data-testid="user-message-bubble"]', 'user-message-dark')

    await edit.click()
    await expect(page.getByTestId('message-edit-form')).toBeVisible()
    await axeIn(page, '[data-testid="user-message-bubble"]', 'user-message-edit-dark')
    await paintTheme(page, 'light')
    await axeIn(page, '[data-testid="user-message-bubble"]', 'user-message-edit-light')
    await page.getByTestId('btn-message-edit-cancel').click()
    await expect(page.getByTestId('message-edit-form')).toBeHidden()
  })

  test('AI models — light and dark', async ({ page }) => {
    await openApp(page)
    await page.goto('/ai/models')
    await expect(page.locator(selectors.models.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await axeReportOnly(page, 'ai-models', 'light')
    await axeReportOnly(page, 'ai-models', 'dark')
  })
})
