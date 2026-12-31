/**
 * Layout UI guard — deterministic geometry contracts for the navigation/UX
 * redesign (see _devextras/planning/20260611-navigation-ia-cleanup.md §5).
 *
 * Layer 1: layout contracts (no horizontal overflow, accessible nav labels,
 *          touch targets, reachability, no menu collision).
 * Layer 2: axe-core a11y/contrast scans, in layout-axe.spec.ts.
 *
 * Runs in the desktop `chromium` project (via @ci) AND the `chromium-mobile`
 * project (via @layout). Visual snapshots (Layer 3) live in visual.spec.ts.
 */
import { test, expect, LOGGED_OUT } from '../test-setup'
import { getAuthHeaders, login, openApp } from '../helpers/auth'
import { CREDENTIALS } from '../config/credentials'
import {
  NAV,
  CHAT,
  composerAction,
  MIN_TARGET_PX,
  isMobileViewport,
  ensureAdvancedMode,
  expectNoHorizontalOverflow,
  expectInsideViewport,
  expectApartInside,
} from '../helpers/layout'
import { ChatHelper } from '../helpers/chat'
import { withNewProject } from '../helpers/projects'
import { selectors } from '../helpers/selectors'
import { getApiUrl, TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'

test.describe('@ci @layout UI guard — chat surface', () => {
  test('landscape phone keeps the drawer and hides the clipped rail', async ({ page }) => {
    // iPhone 14 landscape CSS pixels — wide enough for Tailwind `md`, short
    // enough that the 80px rail used to peek out from behind the chat card.
    await page.setViewportSize({ width: 844, height: 390 })
    await openApp(page)

    await expect(page.locator(NAV.mobileDrawerToggle)).toBeVisible({ timeout: TIMEOUTS.SHORT })
    await expect(page.locator(NAV.sidebar)).toBeHidden()
    await expectNoHorizontalOverflow(page, 'landscape-phone chat')
    await expectInsideViewport(page, CHAT.textInput, 'landscape-phone chat input')
  })

  // The iPhone Duo keeps its clock and battery in a strip at the side. No
  // browser here can fake that inset, so the test sets the width of the strip.
  for (const side of ['left', 'right'] as const) {
    test(`a system bar at the ${side} edge covers no control`, async ({ page }) => {
      const width = 466
      const bar = 84
      await page.setViewportSize({ width, height: 678 })
      await openApp(page)
      await page.evaluate(
        ([edge, px]) => document.documentElement.style.setProperty(`--edge-bar-${edge}`, `${px}px`),
        [side, bar] as const
      )

      const expectClear = async (selector: string, label: string) => {
        const target = page.locator(selector)
        await expect(target, label).toBeVisible({ timeout: TIMEOUTS.SHORT })
        const box = await target.boundingBox()
        expect(box, `${label}: not rendered`).not.toBeNull()
        if (!box) return
        expect(box.x, `${label}: left edge`).toBeGreaterThanOrEqual(side === 'left' ? bar : 0)
        expect(box.x + box.width, `${label}: right edge`).toBeLessThanOrEqual(
          side === 'right' ? width - bar : width
        )
      }

      await expectClear(NAV.mobileDrawerToggle, 'menu button')
      await expectClear('.v2-incognito-toggle', 'incognito button')
      await expectClear(CHAT.textInput, 'chat input')
      await expectNoHorizontalOverflow(page, `chat beside a bar at the ${side}`)

      // The page paints up to the edge; only its content keeps clear.
      // Polled and rounded: the page fades in with a slight scale.
      const messages = page.locator('[data-testid="section-messages"]')
      await expect
        .poll(async () => Math.round((await messages.boundingBox())?.width ?? 0), {
          message: 'messages reach both edges',
          timeout: TIMEOUTS.SHORT,
        })
        .toBe(width)
    })
  }

  test('chat page has no overflow and input is reachable', async ({ page }) => {
    await openApp(page)
    await expectNoHorizontalOverflow(page, 'chat')

    await expectInsideViewport(page, CHAT.textInput, 'chat input')
    await expectInsideViewport(page, composerAction, 'composer action')
  })

  test('primary nav controls carry visible labels and meet target size', async ({ page }) => {
    await openApp(page)
    await ensureAdvancedMode(page)

    if (isMobileViewport(page)) {
      // §4.3: on mobile the top-left toggle opens the push-drawer, which IS
      // the primary nav. Open it, then assert the primary buttons.
      const toggle = page.locator(NAV.mobileDrawerToggle)
      await expect(toggle).toBeVisible({ timeout: TIMEOUTS.SHORT })
      const toggleBox = await toggle.boundingBox()
      expect(toggleBox, 'drawer toggle: not rendered').not.toBeNull()
      if (toggleBox) {
        expect(toggleBox.width, 'drawer toggle: tap target too narrow').toBeGreaterThanOrEqual(
          MIN_TARGET_PX - 4
        )
        expect(toggleBox.height, 'drawer toggle: tap target too short').toBeGreaterThanOrEqual(
          MIN_TARGET_PX - 4
        )
      }

      await toggle.click()
      await expect(page.locator(NAV.mobileDrawer)).toBeVisible({ timeout: TIMEOUTS.SHORT })

      const tabs = page.locator('[data-testid^="btn-mobile-nav-"]')
      const count = await tabs.count()
      // "Shared with me" only renders while chat sharing is enabled.
      const incoming = await page.locator('[data-testid="btn-mobile-nav-incoming"]').count()
      // The chat list sits under these buttons, so there is no History control.
      expect(count, 'drawer renders New/Files/Search/More buttons').toBe(4 + incoming)

      for (let i = 0; i < count; i++) {
        const tab = tabs.nth(i)
        const testid = await tab.getAttribute('data-testid')

        expect(((await tab.textContent()) ?? '').trim() !== '', `${testid}: label empty`).toBe(true)

        const box = await tab.boundingBox()
        expect(box, `${testid}: not rendered`).not.toBeNull()
        if (box) {
          expect(box.height, `${testid}: tap target too short`).toBeGreaterThanOrEqual(
            MIN_TARGET_PX
          )
        }
      }
      return
    }

    await expect(page.locator(NAV.sidebar)).toBeVisible({ timeout: TIMEOUTS.SHORT })
    const navButtons = page.locator('[data-testid^="btn-sidebar-v2-nav-"]')
    const count = await navButtons.count()
    expect(count, 'rail renders nav items').toBeGreaterThanOrEqual(2)

    for (let i = 0; i < count; i++) {
      const btn = navButtons.nth(i)
      const testid = await btn.getAttribute('data-testid')

      // Icon rail: each control has an accessible name and a 44px target.
      // Visible text lives in the context panel, not under the icon.
      const name = (await btn.getAttribute('aria-label')) ?? ''
      expect(name.trim() !== '', `${testid}: accessible name missing`).toBe(true)

      const box = await btn.boundingBox()
      expect(box, `${testid}: not rendered`).not.toBeNull()
      if (box) {
        expect(box.width, `${testid}: tap target too narrow`).toBeGreaterThanOrEqual(MIN_TARGET_PX)
        expect(box.height, `${testid}: tap target too short`).toBeGreaterThanOrEqual(MIN_TARGET_PX)
      }
    }
  })

  test('More section expands with accordion sections and 44px rows (mobile)', async ({ page }) => {
    test.skip(!isMobileViewport(page), 'the push-drawer exists only on phone chrome')

    await openApp(page)
    await ensureAdvancedMode(page)

    // Open the push-drawer first, then reveal the "More" section inline.
    await page.locator(NAV.mobileDrawerToggle).click()
    await expect(page.locator(NAV.mobileDrawer)).toBeVisible({ timeout: TIMEOUTS.SHORT })

    await page.locator(NAV.mobileMore).click()
    const sheet = page.locator(NAV.mobileMoreSheet)
    await expect(sheet).toBeVisible({ timeout: TIMEOUTS.SHORT })
    await expectNoHorizontalOverflow(page, 'more section')

    // §4.4: the section carries the remaining sections + the account block.
    const sections = sheet.locator('[data-testid^="btn-mobile-more-"]')
    expect(await sections.count(), 'more section renders section rows').toBeGreaterThanOrEqual(2)
    await expect(sheet.locator(NAV.mobileMoreAccountSection)).toBeVisible()

    // Accordion: tapping Manage expands four groups (Agents, Automations,
    // Settings, Apps); Apps reveals the directory.
    await sheet.locator(NAV.mobileMoreManage).click()
    await expect(sheet.locator(NAV.mobileMoreGroup('assistants'))).toBeVisible({
      timeout: TIMEOUTS.SHORT,
    })
    await expect(sheet.locator(NAV.mobileMoreGroup('automations'))).toBeVisible()
    await expect(sheet.locator(NAV.mobileMoreGroup('settings'))).toBeVisible()
    await expect(sheet.locator(NAV.mobileMoreGroup('apps'))).toBeVisible()
    await sheet.locator(NAV.mobileMoreGroup('apps')).click()
    await expect(sheet.locator(NAV.mobileMoreApps)).toBeVisible({
      timeout: TIMEOUTS.SHORT,
    })

    // Touch targets: every visible row in the section is >= 44 px tall.
    const rows = sheet.locator(
      '[data-testid^="btn-mobile-more-"], [data-testid^="link-mobile-more-"]'
    )
    const rowCount = await rows.count()
    for (let i = 0; i < rowCount; i++) {
      const row = rows.nth(i)
      if (!(await row.isVisible())) continue
      const testid = await row.getAttribute('data-testid')
      const box = await row.boundingBox()
      expect(box, `${testid}: not rendered`).not.toBeNull()
      if (box) {
        expect(box.height, `${testid}: row too short`).toBeGreaterThanOrEqual(MIN_TARGET_PX)
      }
    }

    // Account rows navigate (regression: dead Subscription tap). Preferences
    // exists for every user level, and shares handleNavigate with the
    // Subscription/Upgrade rows. Navigating closes the drawer (scrim removed).
    const preferencesRow = sheet.locator(NAV.mobileMorePreferences)
    await preferencesRow.scrollIntoViewIfNeeded()
    await preferencesRow.tap()
    // Phone chrome keeps the section list at bare /settings. Desktop would
    // land on /settings/profile.
    await expect(page).toHaveURL(/\/settings\/?$/, { timeout: TIMEOUTS.STANDARD })
    await expect(page.locator('[data-testid="nav-phone-settings"]')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expect(page.locator(NAV.mobileDrawerScrim)).toHaveCount(0, { timeout: TIMEOUTS.SHORT })
  })

  test('chat-input "+" menu does not navigate (menu collision guard)', async ({ page }) => {
    await openApp(page)
    await ensureAdvancedMode(page)

    const toggle = page.locator(CHAT.plusToggle)
    await expect(toggle).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    // On mobile, the first click can be swallowed during layout shifts.
    const panel = page.locator(CHAT.plusPanel)
    await expect(async () => {
      if (await panel.isVisible()) return
      await toggle.click()
      await expect(panel).toBeVisible({ timeout: 2000 })
    }).toPass({ timeout: TIMEOUTS.STANDARD })

    // Contract: the menu picks context / toggles behaviour but never navigates —
    // so the panel itself must contain no link elements (navigation lives inside
    // the sub-pickers as clearly marked link rows).
    await expect(panel.locator('a, [role="link"]')).toHaveCount(0)

    // The standalone manage-folders navigation pill must not come back.
    await expect(panel.locator(CHAT.legacyManageKnowledgeGroupsBtn)).toHaveCount(0)
  })

  test('chat history opens within the viewport', async ({ page }) => {
    await openApp(page)

    // Two surfaces: the in-drawer history list on mobile, the rail modal on
    // desktop.
    if (isMobileViewport(page)) {
      await page.locator(NAV.mobileDrawerToggle).click()
      await expect(page.locator(NAV.mobileDrawer)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(page.locator(NAV.mobileHistorySection)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      // The infinite-scroll sentinel is always rendered (empty or not).
      await expect(page.locator(NAV.mobileHistorySentinel)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expectNoHorizontalOverflow(page, 'drawer history')
    } else {
      await expect(page.locator(NAV.sidebar)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await page.locator(NAV.sidebarV2ChatNav).click()
      await expect(page.locator(NAV.sidebarChats)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expectNoHorizontalOverflow(page, 'chat list panel')
      await expectInsideViewport(page, NAV.sidebarChats, 'chat list panel')
    }
  })

  test('chat survives a 320px ultra-narrow viewport', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 800 })
    await openApp(page)
    await expectNoHorizontalOverflow(page, 'chat @320px')
    await expectInsideViewport(page, composerAction, 'composer action @320px')
    await expectInsideViewport(
      page,
      '[data-testid="section-chat-controls"]',
      'composer controls @320px'
    )
    await expectInsideViewport(page, CHAT.modelToggle, 'model chip @320px')
    const controls = page.locator('[data-testid="section-chat-controls"]')
    const overflow = await controls.evaluate((el) => el.scrollWidth - el.clientWidth)
    expect(overflow, 'composer controls overflow @320px').toBeLessThanOrEqual(1)
  })

  test('composer control bar stays one row for a long and a short model name', async ({ page }) => {
    await openApp(page)
    await expect(page.locator(CHAT.textInput)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    const pickModel = async (preferLong: boolean): Promise<string> => {
      await page.locator(CHAT.modelToggle).click()
      const panel = page.locator('[data-testid="dropdown-model-panel"]')
      await expect(panel).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      const options = panel.locator('.model-option__name')
      const count = await options.count()
      expect(count).toBeGreaterThan(0)
      let chosen = 0
      let chosenName = ''
      for (let i = 0; i < count; i++) {
        const name = (await options.nth(i).innerText()).trim()
        if (
          chosenName === '' ||
          (preferLong ? name.length > chosenName.length : name.length < chosenName.length)
        ) {
          chosen = i
          chosenName = name
        }
      }
      await options.nth(chosen).click()
      await expect(panel).toBeHidden({ timeout: TIMEOUTS.SHORT })
      return chosenName
    }

    const assertBar = async (width: number, modelName: string) => {
      await page.setViewportSize({ width, height: 800 })
      const controls = page.locator('[data-testid="section-chat-controls"]')
      await expect(controls).toBeVisible()
      const spread = await controls.evaluate((el) => {
        const centers = [...el.children].map((child) => {
          const box = child.getBoundingClientRect()
          return box.top + box.height / 2
        })
        return Math.max(...centers) - Math.min(...centers)
      })
      expect(spread, `control bar wraps @${width} for ${modelName}`).toBeLessThanOrEqual(2)
      const overflow = await controls.evaluate((el) => el.scrollWidth - el.clientWidth)
      expect(overflow, `control bar overflows @${width}`).toBeLessThanOrEqual(1)

      const toggle = page.locator(CHAT.modelToggle)
      await expect(toggle).toHaveAttribute(
        'aria-label',
        new RegExp(modelName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
      )
      const box = await toggle.boundingBox()
      expect(box?.height ?? 0).toBeGreaterThanOrEqual(MIN_TARGET_PX)
      for (const selector of [CHAT.plusToggle, composerAction]) {
        const target = await page.locator(selector).boundingBox()
        expect(target?.height ?? 0, selector).toBeGreaterThanOrEqual(MIN_TARGET_PX)
        expect(target?.width ?? 0, selector).toBeGreaterThanOrEqual(MIN_TARGET_PX)
      }
      const files = page.locator('[data-testid="conversation-files-toggle"]')
      if (await files.count()) {
        const filesBox = await files.boundingBox()
        expect(filesBox?.height ?? 0).toBeGreaterThanOrEqual(MIN_TARGET_PX)
      }
      const summary = page.locator('[data-testid="chip-tools-summary"]')
      const badge = page.locator('[data-testid="badge-plus-tools-count"]')
      if (width < 768) {
        await expect(summary).toBeHidden()
      } else {
        expect((await summary.isVisible()) || (await badge.isVisible())).toBeTruthy()
      }
    }

    const longName = await pickModel(true)
    for (const width of [320, 390]) {
      await assertBar(width, longName)
    }
    const shortName = await pickModel(false)
    await assertBar(390, shortName)
  })

  // The narrowest places a chat has: 442px beside a project page in a 1440px
  // window, and the whole width of a phone.
  test('model menu and message footer fit a narrow chat', async ({
    page,
    request,
    credentials,
  }) => {
    test.setTimeout(120_000)
    const phone = isMobileViewport(page)
    if (!phone) await page.setViewportSize({ width: 1440, height: 900 })

    await withNewProject(request, credentials, `Narrow ${Date.now()}`, async (projectId) => {
      const chat = new ChatHelper(page)
      const pane = page.locator(selectors.projects.chatPane)

      await test.step('Arrange: an answer with two versions in the chat of a project', async () => {
        await openApp(page)
        await page.goto(`/projects/${projectId}`)
        await expect(pane.locator(CHAT.textInput)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        const first = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
        await chat.waitForAnswer(first, true)
        const answer = chat.conversationBubbles().nth(first)
        await answer.locator(CHAT.againBtn).click()
        // The two answers become versions of one by a request of their own, sent
        // after the second one is done, and show as one when the chat is read again.
        const linked = page.waitForResponse(
          (res) => /\/messages\/\d+\/turn-link$/.test(new URL(res.url()).pathname) && res.ok(),
          { timeout: TIMEOUTS.EXTREME }
        )
        await chat.pickCiAgainOption(answer)
        await chat.waitForAnswer(first + 1, true)
        await linked
        await chat.reload()
        await expect(pane.locator(CHAT.messageVersions)).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        if (!phone) expect((await pane.boundingBox())?.width ?? 0).toBeLessThan(480)
      })

      await test.step('Assert: the controls of the footer stand side by side or wrap', async () => {
        const answer = chat
          .conversationBubbles()
          .filter({ has: page.locator(CHAT.messageVersions) })
        await expectApartInside(
          answer,
          [
            CHAT.messageTime,
            CHAT.messageInfo,
            CHAT.messageVersions,
            CHAT.messageMore,
            CHAT.againBtn,
          ],
          'message footer'
        )
      })

      await test.step('Assert: the model menu is inside the chat', async () => {
        await pane.locator(CHAT.modelToggle).click()
        await expectApartInside(pane, [CHAT.modelPanel], 'model menu')
      })
    })
  })
})

test.describe('@ci @layout UI guard — key pages', () => {
  test('files page has no overflow and tappable primary action', async ({ page }) => {
    await openApp(page)
    await page.goto('/files')
    await expect(page.locator(selectors.files.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expectNoHorizontalOverflow(page, 'files')

    const longName = 'Mitschrift-2026-10-12-availableexplosionsesposedownstairs-notes.md'
    await page.locator(selectors.files.fileInput).setInputFiles({
      name: longName,
      mimeType: 'text/markdown',
      buffer: Buffer.from('# notes\n'),
    })
    await page.locator(selectors.files.uploadButton).click()
    const row = page.locator('[data-testid="item-file"]:visible').filter({ hasText: longName })
    await expect(row).toBeVisible({ timeout: TIMEOUTS.VERY_LONG })
    await expectNoHorizontalOverflow(page, 'files long name')
    const cardBox = await page.locator('[data-testid="section-table"]').boundingBox()
    const rowBox = await row.boundingBox()
    expect(cardBox, 'files card').not.toBeNull()
    expect(rowBox, 'the uploaded file row').not.toBeNull()
    if (cardBox && rowBox) {
      expect(rowBox.x + rowBox.width, 'file row stays inside the card').toBeLessThanOrEqual(
        cardBox.x + cardBox.width + 1
      )
    }

    if (isMobileViewport(page)) {
      const uploadBtn = page.locator(selectors.files.uploadButton)
      await uploadBtn.scrollIntoViewIfNeeded()
      const box = await uploadBtn.boundingBox()
      expect(box, 'files upload button: not rendered').not.toBeNull()
      if (box) {
        expect(box.height, 'files upload button: tap target too short').toBeGreaterThanOrEqual(
          MIN_TARGET_PX
        )
      }
    }
  })

  test('people page fits a 320px screen', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 800 })
    await login(page, CREDENTIALS.getAdminCredentials())
    await page.goto('/admin/people')
    await expect(page.locator(selectors.admin.sectionUsers)).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expectNoHorizontalOverflow(page, 'people @320px')
    await expectInsideViewport(page, selectors.admin.userSearch, 'user search @320px')
  })

  test('a field is 16px on touch and as compact as before with a mouse', async ({ page }) => {
    await login(page, CREDENTIALS.getAdminCredentials())
    await page.goto('/admin/people')
    const field = page.locator(selectors.admin.userOriginFilter)
    await expect(field).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    // Safari on an iPhone zooms into a focused field below 16px. The 20px lines keep
    // the height, so a dialog with several fields still fits above the keyboard.
    const touch = await page.evaluate(() => matchMedia('(pointer: coarse)').matches)
    await expect(field).toHaveCSS('font-size', touch ? '16px' : '14px')
    await expect(field).toHaveCSS('line-height', '20px')
  })

  test('the phone menu scrolls to its active entry and leaves the page in place', async ({
    page,
  }) => {
    test.skip(!isMobileViewport(page), 'the drawer exists on a phone only')
    await login(page, CREDENTIALS.getAdminCredentials())
    await page.goto('/admin/people')
    await page.locator(NAV.mobileDrawerToggle).click()
    const drawer = page.locator(NAV.mobileDrawer)
    await expect(drawer.locator('[data-nav-active="true"]').last()).toBeInViewport({
      timeout: TIMEOUTS.SHORT,
    })
    // <body> hides its overflow and still scrolls when a script asks for it.
    expect(await page.evaluate(() => document.body.scrollTop)).toBe(0)
  })

  test('the buttons of a dialog stay inside it at 320px in a long language', async ({
    page,
    request,
    credentials,
  }) => {
    await withNewProject(request, credentials, `Dialog ${Date.now()}`, async (projectId) => {
      // With a chat the dialog asks for a third choice.
      const chat = await request.post(`${getApiUrl()}/api/v1/projects/${projectId}/chats`, {
        headers: await getAuthHeaders(request, credentials),
        data: {},
      })
      expect(chat.ok()).toBeTruthy()

      await openApp(page)
      await page.setViewportSize({ width: 320, height: 700 })
      await page.goto(`/projects/${projectId}?lang=fr`)
      await page.locator(selectors.projects.delete).click()
      const row = page.locator(selectors.dialog.cancelBtn).locator('..')
      await expectApartInside(
        row,
        [selectors.dialog.cancelBtn, selectors.dialog.extraBtn, selectors.dialog.confirmBtn],
        'project delete dialog @320px'
      )
    })
  })

  test('apps directory has no overflow', async ({ page }) => {
    await openApp(page)
    await page.goto('/apps')
    await expect(page.locator(selectors.apps.page)).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expectNoHorizontalOverflow(page, 'apps')
  })

  test('AI models page header stays inside the card (B1 regression)', async ({ page }) => {
    await openApp(page)
    await page.goto('/ai/models')
    await expect(page.locator(selectors.models.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expectNoHorizontalOverflow(page, 'ai models')

    // Wait for the catalog so the suggested-models button can appear.
    await expect(page.locator(selectors.models.capabilityItem).first()).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })

    // §2.8 B1: when "Select suggested models" is shown, it must stay inside
    // the viewport on ~390px. The button is hidden while no provider is
    // available, so the check runs only when it is there.
    const resetBtn = page.locator(selectors.models.resetDefaults)
    if (await resetBtn.isVisible()) {
      await resetBtn.scrollIntoViewIfNeeded()
      await expectInsideViewport(page, selectors.models.resetDefaults, 'reset-defaults button')
    }
  })

  test('shared tab navigation shows the tab row or the dropdown, never both', async ({ page }) => {
    await openApp(page)
    await page.goto('/ai/models')
    await expect(page.locator(selectors.models.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    const tabRow = page.locator(`${selectors.models.page} nav.tab-nav[role="tablist"]`)
    const dropdown = page.locator('[data-testid="tab-ai-models-mobile-trigger"]')
    await expect(tabRow).toHaveCount(1)

    if (isMobileViewport(page)) {
      await expect(dropdown).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(tabRow).toBeHidden()
    } else {
      await expect(tabRow).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await expect(dropdown).toBeHidden()
    }
  })

  // The sign-in form only exists for a visitor who is not signed in: the
  // guest-only route guard sends an authenticated one straight to the app, and
  // every test context otherwise carries the worker's session.
  test.describe('signed out', () => {
    test.use(LOGGED_OUT)

    test('login page has no overflow and reachable submit', async ({ page }) => {
      await page.goto('/login')
      await expect(page.locator(selectors.login.submit)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expectNoHorizontalOverflow(page, 'login')
      await expectInsideViewport(page, selectors.login.submit, 'login submit')
    })
  })
})
