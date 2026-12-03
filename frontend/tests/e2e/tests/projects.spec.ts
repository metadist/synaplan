import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp, getAuthHeaders } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

const PROJECTS = selectors.projects

/**
 * J-PJ-1: create a project, fill it with a note, open a chat in it, take it
 * apart again. Skipped where the module is off (the dev stack seeds it off).
 */
/** Projects ship off; the test environment turns them on (backend/.env.test). */
async function projectsEnabled(
  request: import('@playwright/test').APIRequestContext
): Promise<boolean> {
  const headers = await getAuthHeaders(request, CREDENTIALS.getAdminCredentials())
  const res = await request.get(`${getApiUrl()}/api/v1/projects`, { headers })
  return res.ok()
}

test.describe('@ci Projects', () => {
  test.beforeEach(async ({ request }) => {
    test.skip(!(await projectsEnabled(request)), 'PROJECTS_ENABLED is off on this stack')
  })

  test('a project takes a note as a source, hosts a chat and can be deleted', async ({ page }) => {
    const name = `Kitchen ${Date.now()}`
    const noteTitle = 'Zorblax warranty'

    await test.step('Arrange: open the app and create a project from the panel', async () => {
      await openApp(page)
      // The plus only appears while the section is hovered.
      await page.locator(PROJECTS.sidebarToggle).hover()
      await page.locator(PROJECTS.sidebarNew).click()
      const input = page.locator(selectors.dialog.promptInput)
      await input.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await input.fill(name)
      await page.locator(selectors.dialog.confirmBtn).click()
      await expect(page.locator(PROJECTS.name)).toHaveText(name, {
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator(PROJECTS.sidebarList).getByText(name)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })

    await test.step('Act: add a note on the Sources tab', async () => {
      await page.locator(PROJECTS.tabSources).filter({ visible: true }).first().click()
      await page.locator(PROJECTS.addSource).click()
      await page.locator(PROJECTS.addSourceTextTab).click()
      await page.locator(PROJECTS.sourceTextTitle).fill(noteTitle)
      await page.locator(PROJECTS.sourceText).fill('The Zorblax warranty lasts 17 months.')
      await page.locator(PROJECTS.addSourceSubmit).click()
    })

    await test.step('Assert: the note settles on "Ready" and survives a reload', async () => {
      const row = page.locator(PROJECTS.sourceItem).filter({ hasText: noteTitle })
      await expect(row).toHaveAttribute('data-state', 'ready', { timeout: TIMEOUTS.LONG })
      await page.reload()
      await page.locator(PROJECTS.tabSources).filter({ visible: true }).first().click()
      await expect(page.locator(PROJECTS.sourceItem).filter({ hasText: noteTitle })).toHaveCount(
        1,
        { timeout: TIMEOUTS.STANDARD }
      )
    })

    await test.step('Act: start a chat in the project', async () => {
      await page.locator(PROJECTS.tabChats).filter({ visible: true }).first().click()
      await page.locator(PROJECTS.newChat).click()
    })

    await test.step('Assert: the composer names the project', async () => {
      await expect(page.locator(PROJECTS.chatPicker)).toContainText(name, {
        timeout: TIMEOUTS.STANDARD,
      })
    })

    await test.step('Act: take the chat out of the project and back in with the picker', async () => {
      const picker = page.locator(PROJECTS.chatPicker)
      await picker.click()
      await page.locator(PROJECTS.chatPickerNone).click()
      await expect(picker).not.toContainText(name, { timeout: TIMEOUTS.STANDARD })
      await picker.click()
      await page.locator(PROJECTS.chatPickerOption).filter({ hasText: name }).click()
      await expect(picker).toContainText(name, { timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: a project page does not leave a chat marked in the panel', async () => {
      await page.locator(PROJECTS.chatPicker).click()
      await page.locator(PROJECTS.chatPickerOpen).click()
      await expect(page.locator(PROJECTS.name)).toHaveText(name, {
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator(`${selectors.nav.chatV2Row}[class*="--brand"]`)).toHaveCount(0)
    })

    await test.step('Act: pin the project from its row in the panel', async () => {
      const row = page.locator(PROJECTS.sidebarList).locator('li').filter({ hasText: name })
      await row.hover()
      await row.locator(PROJECTS.sidebarRowPin).click()
    })

    await test.step('Assert: the pin shows and survives a reload', async () => {
      const marker = page
        .locator(PROJECTS.sidebarList)
        .locator('li')
        .filter({ hasText: name })
        .locator(PROJECTS.sidebarRowPinned)
      await expect(marker).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await page.reload()
      await expect(marker).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Act: delete the project and keep its chat', async () => {
      await page.locator(PROJECTS.delete).click()
      await page.locator(selectors.dialog.confirmBtn).click()
    })

    await test.step('Assert: the project is gone from the panel', async () => {
      await expect(page.locator(PROJECTS.sidebarSection)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.locator(PROJECTS.sidebarList).getByText(name)).toHaveCount(0, {
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })

  test('New chat in the panel replaces the chat on screen', async ({
    page,
    request,
    credentials,
  }) => {
    const name = `Panel chat ${Date.now()}`
    const earlierText = `message before the project chat ${Date.now()}`
    const headers = await getAuthHeaders(request, credentials)
    const created = await request.post(`${getApiUrl()}/api/v1/projects`, {
      headers,
      data: { name },
    })
    expect(created.ok()).toBeTruthy()
    const projectId = ((await created.json()) as { project: { id: string } }).project.id
    let earlierChatId: string | null = null

    try {
      await test.step('Arrange: a chat with a message is on screen', async () => {
        await openApp(page)
        const chat = new ChatHelper(page)
        await chat.startNewChat()
        await chat.waitForAnswer(await chat.sendMessage(earlierText))
        earlierChatId = await page.evaluate(() =>
          window.localStorage.getItem('synaplan_active_chat_id')
        )
      })

      await test.step('Act: New chat from the project row in the panel', async () => {
        const row = page.locator(PROJECTS.sidebarList).locator('li').filter({ hasText: name })
        await row.hover()
        await row.locator(PROJECTS.sidebarRowMenu).click()
        await page.locator(PROJECTS.sidebarRowNewChat).click()
      })

      await test.step('Assert: the project chat is on screen, the earlier chat is gone', async () => {
        await expect(page.locator(PROJECTS.chatPicker)).toContainText(name, {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(
          page.locator(selectors.chat.userMessageBubble).filter({ hasText: earlierText })
        ).toHaveCount(0)
      })
    } finally {
      await request.delete(`${getApiUrl()}/api/v1/projects/${projectId}?chats=delete`, { headers })
      if (earlierChatId) {
        await request.delete(`${getApiUrl()}/api/v1/chats/${earlierChatId}`, { headers })
      }
    }
  })
})
