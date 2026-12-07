import type { Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { login, openApp } from '../helpers/auth'
import { ChatHelper, openChatManager } from '../helpers/chat'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

const S = selectors.smartSearch

/**
 * Smart Search (Ctrl/Cmd+K): the palette that finds pages, runs commands and
 * switches admin settings in place (J-SR-1, J-SR-4, J-SR-6).
 *
 * The write journey uses PROGRESS_SHOW_TIMINGS: a cosmetic, database-backed
 * switch no other spec reads, so flipping it cannot disturb parallel workers.
 * It is written back to its default after every test.
 *
 * Deterministic and provider-free (@ci): pages and commands come from the
 * in-browser index, settings from the lexical backend search; neither needs
 * an embedding or chat model. Auth: the worker `storageState` is a non-admin
 * user, so the settings tests log in as the seeded admin.
 */
const SETTING_KEY = 'PROGRESS_SHOW_TIMINGS'

const openPalette = async (page: Page) => {
  await page.keyboard.press('ControlOrMeta+k')
  await expect(page.locator(S.panel)).toBeVisible({ timeout: TIMEOUTS.SHORT })
  await expect(page.locator(S.input)).toBeFocused()
}

const search = async (page: Page, text: string) => {
  await page.locator(S.input).fill(text)
}

const settingRow = (page: Page) =>
  page.locator(S.group('setting')).locator(S.row('setting')).filter({ hasText: SETTING_KEY })

test.describe('@ci Smart Search', () => {
  test('finds a page and runs a command from the keyboard', async ({ page }) => {
    await page.goto('/')
    await expect(page.locator(S.openSidebar)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    await test.step('Enter opens the page', async () => {
      await openPalette(page)
      await search(page, 'Show all chats')
      await expect(page.locator(S.group('command'))).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await page.keyboard.press('Enter')
      await expect(page).toHaveURL(/\/chats/, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(S.modal)).toBeHidden()
    })

    await test.step('a command has one action, so Tab opens no pane', async () => {
      await openPalette(page)
      await search(page, 'Switch to dark theme')
      await expect(page.locator(S.group('command'))).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await page.keyboard.press('Tab')
      // A command only runs, so there is no second action and no pane.
      await expect(page.locator(S.actionPane)).toHaveCount(0)
      await page.keyboard.press('Enter')
      await expect(page.locator('html')).toHaveClass(/\bdark\b/)
      await expect(page.locator(S.modal)).toBeHidden()
    })
  })

  test('a word for a setting opens the settings page that holds it', async ({ page }) => {
    await page.goto('/')
    await expect(page.locator(S.openSidebar)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    await openPalette(page)
    // German for "light": synonyms match in every locale, and a bare
    // /settings would land on Profile, where there is no theme picker.
    await search(page, 'hell')
    await page
      .locator(S.group('page'))
      .locator(S.row('page'))
      .filter({ hasText: 'Language & appearance' })
      .click()

    await expect(page).toHaveURL(/\/settings\/appearance$/, { timeout: TIMEOUTS.STANDARD })
    await expect(page.locator(selectors.settings.themeSection)).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
  })

  test('a word for an app opens its page from the Apps directory', async ({ page }) => {
    await page.goto('/')
    await expect(page.locator(S.openSidebar)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    await openPalette(page)
    // "imap" is not in the card's name: it comes from the app's own search words.
    await search(page, 'imap')
    await page
      .locator(S.group('page'))
      .locator(S.row('page'))
      .filter({ hasText: 'Mailbox automation' })
      .click()

    await expect(page).toHaveURL(/\/apps\/mailbox$/, { timeout: TIMEOUTS.STANDARD })
    await expect(page.locator(S.modal)).toBeHidden()
  })

  test.describe('settings', () => {
    test.beforeEach(async ({ page }) => {
      await login(page, CREDENTIALS.getAdminCredentials())
    })

    test.afterEach(async ({ page }) => {
      const res = await page.request.put(`${getApiUrl()}/api/v1/admin/config/values`, {
        data: { key: SETTING_KEY, value: 'true' },
      })
      expect(res.ok(), `restore ${SETTING_KEY}`).toBeTruthy()
    })

    test('switches a setting in place, confirms first, and undoes from the toast', async ({
      page,
    }) => {
      await openPalette(page)
      await search(page, SETTING_KEY)
      const row = settingRow(page)
      await expect(row).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      const toggle = row.locator(S.settingToggle)
      await expect(toggle).toHaveAttribute('aria-checked', 'true')

      await test.step('cancel keeps the value', async () => {
        await toggle.click()
        await expect(page.locator(selectors.dialog.confirmBtn)).toBeVisible()
        await page.locator(selectors.dialog.cancelBtn).click()
        await expect(toggle).toHaveAttribute('aria-checked', 'true')
      })

      await test.step('confirm switches it and focus comes back to the switch', async () => {
        await toggle.click()
        await page.locator(selectors.dialog.confirmBtn).click()
        await expect(toggle).toHaveAttribute('aria-checked', 'false')
        // The switch is busy while it saves; focus must not fall to the page.
        await expect(toggle).toBeFocused()
        await page.keyboard.press('Escape')
        await expect(page.locator(S.input)).toBeFocused()
      })

      await test.step('Undo restores it and the keyboard stays in the palette', async () => {
        const toast = page
          .locator(selectors.toast.item)
          .filter({ has: page.locator(selectors.toast.action) })
        await expect(toast).toBeVisible()
        await toast.locator(selectors.toast.action).click()
        await expect(toggle).toHaveAttribute('aria-checked', 'true', {
          timeout: TIMEOUTS.STANDARD,
        })
        // The toast with the focused Undo button goes away.
        await expect(page.locator(S.input)).toBeFocused()
        await page.keyboard.press('Escape')
        await expect(page.locator(S.modal)).toBeHidden()
      })
    })

    test('Ctrl/Cmd+K leaves the confirmation of the palette alone', async ({ page }) => {
      await openPalette(page)
      await search(page, SETTING_KEY)
      const toggle = settingRow(page).locator(S.settingToggle)
      await expect(toggle).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await toggle.click()
      const cancel = page.locator(selectors.dialog.cancelBtn)
      const dialogHasFocus = page.locator(selectors.dialog.panelWithFocus)
      await expect(cancel).toBeVisible()
      await expect(dialogHasFocus).toBeVisible()

      await page.keyboard.press('ControlOrMeta+k')
      await expect(dialogHasFocus).toBeVisible()

      await page.keyboard.press('Escape')
      await expect(cancel).toBeHidden()
      await expect(page.locator(S.panel)).toBeVisible()
      await expect(toggle).toBeFocused()
      await expect(toggle).toHaveAttribute('aria-checked', 'true')
    })

    test('Enter in the action pane asks before it switches a setting', async ({ page }) => {
      await openPalette(page)
      await search(page, SETTING_KEY)
      const row = settingRow(page)
      await expect(row).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await row.hover()

      await page.keyboard.press('Tab')
      await expect(page.locator(S.actionPane)).toBeVisible()
      await expect(page.locator(S.action('switch'))).toBeVisible()
      await page.keyboard.press('ArrowDown')
      // The same Enter must not also press the confirmation it opens.
      await page.keyboard.press('Enter')
      await expect(page.locator(selectors.dialog.confirmBtn)).toBeVisible()
      await expect(row.locator(S.settingToggle)).toHaveAttribute('aria-checked', 'true')
      await page.locator(selectors.dialog.cancelBtn).click()
      await expect(row.locator(S.settingToggle)).toHaveAttribute('aria-checked', 'true')
    })

    test('Tab reaches the inline switch and Esc goes back to the search field', async ({
      page,
    }) => {
      await openPalette(page)
      await search(page, SETTING_KEY)
      const row = settingRow(page)
      await expect(row).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await row.hover()

      await page.keyboard.press('Tab')
      await expect(page.locator(S.actionPane)).toBeVisible()
      await page.keyboard.press('Tab')
      await expect(page.locator(S.actionPane)).toHaveCount(0)
      await expect(row.locator(S.settingToggle)).toBeFocused()

      await page.keyboard.press('Escape')
      await expect(page.locator(S.input)).toBeFocused()
      await expect(page.locator(S.panel)).toBeVisible()
    })
  })

  test.describe('a setting under More settings', () => {
    test.beforeEach(async ({ page }) => {
      await login(page, CREDENTIALS.getAdminCredentials())
    })

    // The hit links the backend tab (`tab=outbound`); the page shows that
    // section as `more_outbound`. System configuration stays mounted, so the
    // link is resolved by the page, not by the route guard.
    test('opens its tab while System configuration is on screen', async ({ page }) => {
      await page.goto('/admin/config?tab=auth')
      await expect(page.locator(selectors.admin.configTab('auth'))).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })

      await openPalette(page)
      await search(page, 'EGRESS_MODE')
      const row = page
        .locator(S.group('setting'))
        .locator(S.row('setting'))
        .filter({ hasText: 'EGRESS_MODE' })
      await expect(row).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await row.click()

      await expect(page.locator(selectors.admin.configTab('more_outbound'))).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator(selectors.admin.configTab('auth'))).toHaveCount(0)
      await expect(page.locator(selectors.admin.configFieldHighlighted)).toContainText(
        'EGRESS_MODE'
      )
    })
  })

  test.describe('next to other dialogs', () => {
    let chatId: string | null = null

    test.afterEach(async ({ page }) => {
      if (chatId === null) return
      // Already gone when the test got to its own delete; 404 is fine then.
      await page.request.delete(`${getApiUrl()}/api/v1/chats/${chatId}`)
      chatId = null
    })

    test('Ctrl/Cmd+K does not open the palette behind a pending confirmation', async ({ page }) => {
      const chat = new ChatHelper(page)

      await test.step('Arrange: a chat and its delete confirmation', async () => {
        await openApp(page)
        await chat.startNewChat()
        chatId = await page.evaluate(() => window.localStorage.getItem('synaplan_active_chat_id'))
        await chat.sendMessage(`palette layers ${Date.now()}`)
        const list = await openChatManager(page)
        const row = list.locator(selectors.nav.chatV2Row).first()
        await row.hover()
        await row.locator(selectors.nav.chatV2RowMenu).click({ force: true })
        await page.locator(selectors.nav.chatV2Delete).click()
        await expect(page.locator(selectors.dialog.panelWithFocus)).toBeVisible({
          timeout: TIMEOUTS.SHORT,
        })
      })

      await test.step('the shortcut leaves the keyboard in the dialog', async () => {
        await page.keyboard.press('ControlOrMeta+k')
        await expect(page.locator(selectors.dialog.panelWithFocus)).toBeVisible()
        await expect(page.locator(S.modal)).toHaveCount(0)
      })

      await test.step('after the answer the shortcut opens the palette again', async () => {
        await page.locator(selectors.dialog.confirmBtn).click()
        await expect(page.locator(selectors.dialog.confirmBtn)).toBeHidden()
        await openPalette(page)
      })
    })

    test('Esc closes the palette and leaves the modal under it open', async ({ page }) => {
      await openApp(page)
      await page.goto('/ai/models?tab=topics')
      await expect(page.locator(selectors.taskPrompts.overview)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await page.locator(selectors.taskPrompts.btnCreate).click()
      const createModal = page.locator(selectors.taskPrompts.createModal)
      await expect(createModal).toBeVisible({ timeout: TIMEOUTS.SHORT })

      await openPalette(page)
      await page.keyboard.press('Escape')
      await expect(page.locator(S.modal)).toBeHidden()
      await expect(createModal).toBeVisible()

      await page.keyboard.press('Escape')
      await expect(createModal).toBeHidden()
    })
  })

  test('clicks inside the open palette leave its keys working', async ({ page, context }) => {
    await page.goto('/')
    await expect(page.locator(S.openSidebar)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await openPalette(page)
    await search(page, 'hell')
    const row = page
      .locator(S.group('page'))
      .locator(S.row('page'))
      .filter({ hasText: 'Language & appearance' })

    await test.step('a row that keeps the palette open leaves focus in the field', async () => {
      // Ctrl/Cmd+click opens the page in a new tab; the palette stays open.
      const newTab = context.waitForEvent('page')
      await row.click({ modifiers: ['ControlOrMeta'] })
      await (await newTab).close()
      await expect(page.locator(S.panel)).toBeVisible()
      await expect(page.locator(S.input)).toBeFocused()
    })

    await test.step('after a click on the preview, Esc still closes the palette', async () => {
      // Plain text: the browser moves focus to the page.
      await page.locator(S.preview).click({ position: { x: 16, y: 16 } })
      await expect(page.locator(S.input)).not.toBeFocused()
      await page.keyboard.press('Escape')
      await expect(page.locator(S.modal)).toBeHidden()
    })
  })

  test('the Enter that picks an IME candidate does not run a result', async ({
    page,
    browserName,
  }) => {
    test.skip(
      browserName !== 'chromium',
      'the IME is driven through the Chromium DevTools protocol'
    )
    await page.goto('/')
    await expect(page.locator(S.openSidebar)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await openPalette(page)
    await search(page, 'Show all chats')
    await expect(page.locator(S.group('command'))).toBeVisible({ timeout: TIMEOUTS.SHORT })

    const cdp = await page.context().newCDPSession(page)
    await cdp.send('Input.imeSetComposition', { text: 'かな', selectionStart: 2, selectionEnd: 2 })
    await page.keyboard.press('Enter')
    await cdp.send('Input.insertText', { text: 'かな' })

    // Running the row would close the palette and move focus back to the
    // page at once; the fade-out alone would still show the field.
    await expect(page.locator(S.input)).toBeFocused()
    await expect(page.locator(S.input)).toHaveValue('Show all chatsかな')
    await expect(page).not.toHaveURL(/\/chats/)
  })

  test('"Ask in chat" sends the question once; a link only fills the composer', async ({
    page,
  }) => {
    const question = `palette question ${Date.now()}`
    const userBubbles = page.locator(selectors.chat.userMessageBubble).filter({ hasText: question })

    await test.step('a crafted link never sends', async () => {
      await page.goto(`/?prefill=${encodeURIComponent(question)}&send=1`)
      await expect(page.locator(selectors.chat.textInput)).toHaveValue(question, {
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page).not.toHaveURL(/prefill=|send=/)
      await expect(userBubbles).toHaveCount(0)
      await page.locator(selectors.chat.textInput).fill('')
    })

    await test.step('the palette action sends it', async () => {
      await openPalette(page)
      await search(page, question)
      const ask = page.locator(S.result('ask:chat'))
      await expect(ask).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await ask.click()
      await expect(page.locator(S.modal)).toBeHidden()
      await expect(userBubbles).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
    })
  })

  test('opens from the mobile drawer at 320 px in dark theme', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 800 })
    await page.emulateMedia({ colorScheme: 'dark' })
    await page.goto('/')
    await page.locator(selectors.nav.mobileDrawerToggle).click()
    await page.locator(S.openMobile).click()
    const panel = page.locator(S.panel)
    await expect(panel).toBeVisible({ timeout: TIMEOUTS.SHORT })

    const box = await panel.boundingBox()
    expect(box, 'palette panel is laid out').not.toBeNull()
    expect(box!.x).toBeGreaterThanOrEqual(0)
    expect(box!.x + box!.width).toBeLessThanOrEqual(320)
    // The preview column is a desktop aid; the list keeps the whole width.
    await expect(page.locator(S.preview)).toBeHidden()

    await search(page, 'Show all chats')
    await expect(page.locator(S.group('command'))).toBeVisible({ timeout: TIMEOUTS.SHORT })
  })
})
