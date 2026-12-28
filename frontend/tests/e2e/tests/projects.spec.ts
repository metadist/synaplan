import { readFile } from 'node:fs/promises'
import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp, getAuthHeaders } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'
import { axeIn, expectNoHorizontalOverflow } from '../helpers/layout'
import { withNewProject } from '../helpers/projects'

const PROJECTS = selectors.projects

/**
 * J-PJ-1: create a project, fill it with a note, open a chat in it, take it
 * apart again. Skipped where the module is off (an install can pin PROJECTS_ENABLED=0).
 */
/** Projects ship on; the test environment pins them on as well (backend/.env.test). */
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

  test('a project takes a note as a file, hosts a chat and can be deleted', async ({ page }) => {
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

    await test.step('Assert: a project without a chat opens on Files', async () => {
      await expect(page.locator(PROJECTS.filesEmpty)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Act: write a text from "New"', async () => {
      await page.locator(PROJECTS.filesNew).click()
      await page.locator(PROJECTS.filesNewText).click()
      await page.locator(PROJECTS.addTextTitle).fill(noteTitle)
      await page.locator(PROJECTS.addText).fill('The Zorblax warranty lasts 17 months.')
      await page.locator(PROJECTS.addSubmit).click()
    })

    await test.step('Assert: the note is read and survives a reload', async () => {
      const row = page.locator(PROJECTS.fileItem).filter({ hasText: noteTitle })
      await expect(row).toHaveAttribute('data-state', 'ready', { timeout: TIMEOUTS.LONG })
      await page.reload()
      await page.locator(PROJECTS.tabFiles).filter({ visible: true }).first().click()
      await expect(page.locator(PROJECTS.fileItem).filter({ hasText: noteTitle })).toHaveCount(1, {
        timeout: TIMEOUTS.STANDARD,
      })
    })

    await test.step('Assert: the AI tab says what the project remembers', async () => {
      await page.locator(PROJECTS.tabAi).filter({ visible: true }).first().click()
      await expect(page.locator(PROJECTS.memoryRule)).toBeVisible()
    })

    await test.step('Act: start a chat in the project', async () => {
      // The chat sits beside the tabs; its other chats are behind its title.
      await page.locator(PROJECTS.chatSwitch).click()
      await page.locator(PROJECTS.chatSwitchNew).click()
      // Until the server has made it, the chat from before is on screen, and it looks the same.
      await expect(page).toHaveURL(/[?&]chat=\d+/, { timeout: TIMEOUTS.STANDARD })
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

    await test.step('Assert: Export downloads the project as one ZIP', async () => {
      const [download] = await Promise.all([
        page.waitForEvent('download', { timeout: TIMEOUTS.STANDARD }),
        page.locator(PROJECTS.export).click(),
      ])
      expect(download.suggestedFilename()).toBe(`${name}.zip`)
      // The ZIP is not packed, so its text can be read as it is.
      const zip = await readFile(await download.path(), 'utf8')
      expect(zip.startsWith('PK')).toBe(true)
      expect(zip).toContain('project.json')
      expect(zip).toContain('The Zorblax warranty lasts 17 months.')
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
  /** A project made over the API, opened on its page; removed when the test ends. */
  async function withProject(
    page: import('@playwright/test').Page,
    request: import('@playwright/test').APIRequestContext,
    credentials: Parameters<typeof getAuthHeaders>[1],
    run: (projectId: string) => Promise<void>
  ): Promise<void> {
    await withNewProject(request, credentials, `Files ${Date.now()}`, async (projectId) => {
      await openApp(page)
      await page.goto(`/projects/${projectId}`)
      await expect(page.locator(PROJECTS.filesEmpty)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await run(projectId)
    })
  }

  /** A calendar day this many days from today, as the board stores it. */
  const dayFromNow = (days: number): string => {
    const day = new Date()
    day.setDate(day.getDate() + days)
    const two = (part: number) => String(part).padStart(2, '0')
    return `${day.getFullYear()}-${two(day.getMonth() + 1)}-${two(day.getDate())}`
  }

  test('J-PJ-32: tasks and dates are listed by day, ticked, removed and put back', async ({
    page,
    request,
    credentials,
  }) => {
    await withProject(page, request, credentials, async (projectId) => {
      const headers = await getAuthHeaders(request, credentials)
      const items = `${getApiUrl()}/api/v1/projects/${projectId}/items`
      test.skip(!(await request.get(items, { headers })).ok(), 'the board is off on this stack')
      for (const data of [
        { kind: 'task', title: 'Call the bank', dueAt: dayFromNow(-2), allDay: true },
        { kind: 'task', title: 'Buy a rake' },
        { kind: 'date', title: 'Notary', startAt: dayFromNow(2), allDay: true },
      ]) {
        expect((await request.post(items, { headers, data })).ok()).toBeTruthy()
      }
      const item = (title: string) => page.locator(PROJECTS.boardItem).filter({ hasText: title })

      await test.step('Assert: with a plan the page opens on the Overview, which names what is next', async () => {
        await page.reload()
        const next = page.locator(PROJECTS.overviewCard('tasks')).filter({ visible: true })
        await expect(next).toContainText('Call the bank', { timeout: TIMEOUTS.STANDARD })
        await expect(page.locator(PROJECTS.overviewCard('dates'))).toContainText('Notary')
        await expect(page.locator(PROJECTS.overviewProgress)).toContainText('0')
        await expect(page.locator(PROJECTS.overviewCard('costs'))).toHaveCount(0)
      })

      await test.step('Assert: the Tasks tab counts the open tasks and sorts them by day', async () => {
        const tab = page.locator(PROJECTS.tabTasks).filter({ visible: true }).first()
        await expect(tab).toContainText('2', { timeout: TIMEOUTS.STANDARD })
        await page.locator(PROJECTS.overviewAllTasks).click()
        await expect(page.locator(PROJECTS.boardGroup('overdue'))).toContainText('Call the bank')
        await expect(page.locator(PROJECTS.boardGroup('noDate'))).toContainText('Buy a rake')
        await expect(item('Notary')).toHaveCount(0)
      })

      await test.step('Act: tick the overdue task', async () => {
        await item('Call the bank').locator(PROJECTS.boardItemDone).check()
      })

      await test.step('Assert: it is done, on the tab and after a reload', async () => {
        await expect(page.locator(PROJECTS.boardGroup('done'))).toContainText('Call the bank')
        await expect(page.locator(PROJECTS.boardGroup('overdue'))).toHaveCount(0)
        await page.reload()
        await page.locator(PROJECTS.tabTasks).filter({ visible: true }).first().click()
        await expect(item('Call the bank')).toHaveAttribute('data-state', 'done', {
          timeout: TIMEOUTS.STANDARD,
        })
        await page.locator(PROJECTS.boardFilter('open')).click()
        await expect(item('Call the bank')).toHaveCount(0)
        await expect(item('Buy a rake')).toBeVisible()
      })

      await test.step('Act: remove the other task, then undo', async () => {
        await item('Buy a rake').locator(PROJECTS.boardItemRemove).click()
        await expect(item('Buy a rake')).toHaveCount(0)
        await page.locator(selectors.notification.action).click()
      })

      await test.step('Assert: the task is back and open', async () => {
        await expect(item('Buy a rake')).toHaveAttribute('data-state', 'open', {
          timeout: TIMEOUTS.STANDARD,
        })
      })

      await test.step('Act: add a task with the keyboard, in the line above the list', async () => {
        await page.locator(PROJECTS.quickInput).fill('Water the plants')
        await page.keyboard.press('Enter')
      })

      await test.step('Assert: it is on the list and after a reload, and the line is empty', async () => {
        await expect(item('Water the plants')).toHaveAttribute('data-state', 'open', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(PROJECTS.quickStatus)).toContainText('Water the plants')
        await expect(page.locator(PROJECTS.quickInput)).toHaveValue('')
        await page.reload()
        await page.locator(PROJECTS.tabTasks).filter({ visible: true }).first().click()
        await expect(item('Water the plants')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      })

      await test.step('Assert: the Calendar tab lists the date under the next seven days', async () => {
        await page.locator(PROJECTS.tabCalendar).filter({ visible: true }).first().click()
        await expect(page.locator(PROJECTS.boardGroup('week'))).toContainText('Notary')
        await expect(item('Buy a rake')).toHaveCount(0)
        await page.locator(PROJECTS.boardFilter('past')).click()
        await expect(item('Notary')).toHaveCount(0)
      })

      await test.step('Act: add a date without a day', async () => {
        await page.locator(PROJECTS.boardFilter('upcoming')).click()
        await page.locator(PROJECTS.quickInput).fill('Handover of the keys')
        await page.locator(PROJECTS.quickAdd).click()
      })

      await test.step('Assert: nothing is added, and what was typed stays', async () => {
        await expect(page.locator(PROJECTS.quickProblem)).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(PROJECTS.quickInput)).toHaveValue('Handover of the keys')
        await expect(item('Handover of the keys')).toHaveCount(0)
      })

      await test.step('Assert: the tab is accessible and does not scroll sideways', async () => {
        await axeIn(page, PROJECTS.page, 'project-calendar')
        await expectNoHorizontalOverflow(page, 'project-calendar')
      })
    })
  })

  test('J-PJ-34: the search of a project finds what was said and what is on its board', async ({
    page,
    request,
    credentials,
  }) => {
    await withProject(page, request, credentials, async (projectId) => {
      const headers = await getAuthHeaders(request, credentials)
      const items = `${getApiUrl()}/api/v1/projects/${projectId}/items`
      const added = await request.post(items, {
        headers,
        data: { kind: 'task', title: 'Order the zorblax tiles' },
      })
      test.skip(!added.ok(), 'the board is off on this stack')
      const field = page.locator(PROJECTS.searchField)
      const said = page.locator(PROJECTS.searchHit('message')).filter({ hasText: 'quimbel' })

      await test.step('Arrange: say something in a chat of the project', async () => {
        const chat = new ChatHelper(page)
        await chat.waitForAnswer(await chat.sendMessage('The quimbel tap costs 240 euros'))
      })

      await test.step('Act and assert: a question finds the message, and opens it', async () => {
        await field.fill('What did we say about the quimbel?')
        await expect(said.first()).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await axeIn(page, PROJECTS.page, 'project-search')
        await expectNoHorizontalOverflow(page, 'project-search')
        await said.first().click()
        await expect(page.locator(PROJECTS.searchPanel)).toBeHidden()
        await expect(page.locator(selectors.chat.userMessageBubble)).toContainText('quimbel')
      })

      await test.step('Act and assert: a task opens on its tab, with the keyboard alone', async () => {
        await field.fill('zorblax')
        await expect(page.locator(PROJECTS.searchHit('item'))).toHaveCount(1, {
          timeout: TIMEOUTS.STANDARD,
        })
        await page.keyboard.press('ArrowDown')
        await page.keyboard.press('Enter')
        const row = page.locator(PROJECTS.boardItem).filter({ hasText: 'zorblax' })
        await expect(row).toBeVisible()
        await expect(row).toBeFocused()
      })

      await test.step('Act and assert: a word nobody said finds nothing', async () => {
        await field.fill('kwarblex')
        await expect(page.locator(PROJECTS.searchNothing)).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
      })
    })
  })

  test('J-PJ-33: a note is added, corrected, removed and put back under AI', async ({
    page,
    request,
    credentials,
  }) => {
    await withProject(page, request, credentials, async (projectId) => {
      const headers = await getAuthHeaders(request, credentials)
      const items = `${getApiUrl()}/api/v1/projects/${projectId}/items`
      test.skip(!(await request.get(items, { headers })).ok(), 'the board is off on this stack')
      const note = (title: string) => page.locator(PROJECTS.boardItem).filter({ hasText: title })
      const openAi = () => page.locator(PROJECTS.tabAi).filter({ visible: true }).first().click()

      await test.step('Assert: the AI tab opens on the empty notes', async () => {
        await openAi()
        await expect(page.locator(PROJECTS.notesEmpty)).toBeVisible()
        await expect(page.locator(PROJECTS.memoryRule)).toBeVisible()
        await expect(page.locator(PROJECTS.instructionsInput)).toBeHidden()
      })

      await test.step('Act: add a note with the keyboard', async () => {
        await page.locator(PROJECTS.noteInput).fill('The budget is 420,000 €')
        await page.keyboard.press('Enter')
      })

      await test.step('Assert: it is on the list as typed, and after a reload', async () => {
        await expect(note('420,000 €')).toHaveAttribute('data-state', 'open', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(PROJECTS.noteStatus)).toContainText('420,000 €')
        await page.reload()
        await openAi()
        await expect(note('420,000 €').locator(PROJECTS.noteSource)).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
      })

      await test.step('Act: correct it', async () => {
        await note('420,000 €').locator(PROJECTS.noteEdit).click()
        await page.locator(PROJECTS.noteTitle).fill('The budget is 380,000 €')
        await page.locator(PROJECTS.noteSave).click()
      })

      await test.step('Assert: only the corrected note is left', async () => {
        await expect(note('380,000 €')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(note('420,000 €')).toHaveCount(0)
      })

      await test.step('Act: remove it, then undo', async () => {
        await note('380,000 €').locator(PROJECTS.boardItemRemove).click()
        await expect(note('380,000 €')).toHaveCount(0)
        await page.locator(selectors.notification.action).click()
      })

      await test.step('Assert: it is back, and the tab is accessible', async () => {
        await expect(note('380,000 €')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await axeIn(page, PROJECTS.page, 'project-notes')
        await expectNoHorizontalOverflow(page, 'project-notes')
      })

      await test.step('Assert: Instructions shows the instructions in place of the notes', async () => {
        await page.locator(PROJECTS.aiPart('instructions')).click()
        await expect(page.locator(PROJECTS.instructionsInput)).toBeVisible()
        await expect(page.locator(PROJECTS.noteInput)).toBeHidden()
      })
    })
  })

  test('J-PJ-25: what a file proposed is added or rejected in one go, and waits again after Undo', async ({
    page,
    request,
    credentials,
  }) => {
    await withProject(page, request, credentials, async (projectId) => {
      const headers = await getAuthHeaders(request, credentials)
      const items = `${getApiUrl()}/api/v1/projects/${projectId}/items`
      test.skip(!(await request.get(items, { headers })).ok(), 'the board is off on this stack')
      for (const title of ['Pay the deposit', 'Send the offer back']) {
        const data = { kind: 'task', title }
        expect((await request.post(items, { headers, data })).ok()).toBeTruthy()
      }
      // Only a model proposes, and this stack has none: the page gets the two
      // tasks as proposals of a file, and the answers are kept here.
      type Item = { id: string; state: string }
      const answered = new Map<string, string>()
      const asProposals = (list: Item[]) =>
        list.map((item) => ({
          ...item,
          state: answered.get(item.id) ?? 'proposed',
          sourceKind: 'file',
          sourceFile: { id: 1, name: 'Offer.pdf' },
        }))
      const stored = async () =>
        ((await (await request.get(items, { headers })).json()) as { items: Item[] }).items
      await page.route(/\/projects\/[^/]+\/items(\?.*)?$/, async (route) => {
        const shown = asProposals(await stored()).filter((item) => item.state !== 'dropped')
        await route.fulfill({ json: { success: true, items: shown } })
      })
      await page.route(/\/projects\/[^/]+\/items\/answer$/, async (route) => {
        const sent = route.request().postDataJSON() as { items: string[]; answer: string }
        const state = { accept: 'open', reject: 'dropped', undo: 'proposed' }[sent.answer]
        for (const id of sent.items) answered.set(id, state ?? 'proposed')
        const changed = asProposals(await stored()).filter((item) => sent.items.includes(item.id))
        await route.fulfill({ json: { success: true, items: changed, kept: 0 } })
      })

      const source = page.locator(PROJECTS.confirmSource).filter({ hasText: 'Offer.pdf' })
      const undo = () => page.locator(selectors.notification.action).click()

      await test.step('Assert: the Overview opens on what the file proposed', async () => {
        await page.reload()
        await expect(source.locator(PROJECTS.boardItem)).toHaveCount(2, {
          timeout: TIMEOUTS.STANDARD,
        })
        await axeIn(page, PROJECTS.page, 'project-to-confirm')
        await expectNoHorizontalOverflow(page, 'project-to-confirm')
      })

      await test.step('Act: reject all with the keyboard, then undo', async () => {
        await source.locator(PROJECTS.confirmRejectAll).focus()
        await page.keyboard.press('Enter')
        await expect(source).toHaveCount(0)
        await undo()
      })

      await test.step('Assert: both wait again', async () => {
        await expect(source.locator(PROJECTS.boardItem)).toHaveCount(2)
      })

      await test.step('Act: add all', async () => {
        await source.locator(PROJECTS.confirmAddAll).click()
      })

      await test.step('Assert: both are tasks of the project', async () => {
        await expect(source).toHaveCount(0)
        const tasks = page.locator(PROJECTS.overviewCard('tasks'))
        await expect(tasks).toContainText('Pay the deposit')
        await expect(tasks).toContainText('Send the offer back')
      })
    })
  })

  const textFile = (name: string, text: string) => ({
    name,
    mimeType: 'text/plain',
    buffer: Buffer.from(text),
  })

  const fileRow = (page: import('@playwright/test').Page, name: string) =>
    page.locator(PROJECTS.fileItem).filter({ hasText: name })

  const group = (page: import('@playwright/test').Page, name: string) =>
    page.locator(`${PROJECTS.fileGroup}[data-group="${name}"]`)

  // @crossbrowser: a drop and its DataTransfer differ between engines.
  test('@crossbrowser J-PJ-21: files arrive by the chooser, the keyboard and a drop anywhere', async ({
    page,
    request,
    credentials,
  }) => {
    await withProject(page, request, credentials, async () => {
      await test.step('Act: upload through "New" and the file chooser', async () => {
        const chooser = page.waitForEvent('filechooser')
        await page.locator(PROJECTS.filesNew).click()
        await page.locator(PROJECTS.filesNewUpload).click()
        await (await chooser).setFiles([textFile('chooser-note.txt', 'Rent is due on the 3rd.')])
        await expect(fileRow(page, 'chooser-note.txt')).toHaveCount(1, {
          timeout: TIMEOUTS.STANDARD,
        })
      })

      await test.step('Act: upload with the keyboard only', async () => {
        const chooser = page.waitForEvent('filechooser')
        await page.locator(PROJECTS.filesNew).focus()
        await page.keyboard.press('Enter')
        await expect(page.locator(PROJECTS.filesNewUpload)).toBeFocused()
        await page.keyboard.press('Enter')
        await (await chooser).setFiles([textFile('keyboard-note.txt', 'The meter reads 4411.')])
        await expect(fileRow(page, 'keyboard-note.txt')).toHaveCount(1, {
          timeout: TIMEOUTS.STANDARD,
        })
      })

      await test.step('Act: drop a file on the page, away from the list', async () => {
        const transfer = await page.evaluateHandle(() => {
          const data = new DataTransfer()
          data.items.add(new File(['The boiler was serviced in May.'], 'dropped-note.txt'))
          return data
        })
        const target = page.locator(PROJECTS.name)
        await target.dispatchEvent('dragenter', { dataTransfer: transfer })
        await expect(page.locator(PROJECTS.dropOverlay)).toBeVisible()
        await target.dispatchEvent('dragover', { dataTransfer: transfer })
        await target.dispatchEvent('drop', { dataTransfer: transfer })
        await expect(page.locator(PROJECTS.dropOverlay)).toHaveCount(0)
        await expect(fileRow(page, 'dropped-note.txt')).toHaveCount(1, {
          timeout: TIMEOUTS.STANDARD,
        })
      })

      await test.step('Assert: a drop that brings no file says what to do', async () => {
        const empty = await page.evaluateHandle(() => new DataTransfer())
        await page.locator(PROJECTS.name).dispatchEvent('drop', { dataTransfer: empty })
        await expect(page.locator(PROJECTS.filesNoFile)).toBeVisible()
      })

      await test.step('Assert: all three files are read', async () => {
        for (const name of ['chooser-note.txt', 'keyboard-note.txt', 'dropped-note.txt']) {
          await expect(fileRow(page, name)).toHaveAttribute('data-state', 'ready', {
            timeout: TIMEOUTS.LONG,
          })
        }
      })
    })
  })

  test('J-PJ-22: files move into groups, one and several, with Undo', async ({
    page,
    request,
    credentials,
  }) => {
    await withProject(page, request, credentials, async () => {
      await test.step('Arrange: three files in the project', async () => {
        await page
          .locator(PROJECTS.filesUploadInput)
          .setInputFiles([
            textFile('bank-a.txt', 'Statement for March.'),
            textFile('bank-b.txt', 'Statement for April.'),
            textFile('misc.txt', 'A shopping list.'),
          ])
        await expect(page.locator(PROJECTS.fileItem)).toHaveCount(3, { timeout: TIMEOUTS.STANDARD })
        // The files settle before they are moved, so no sorting toast lands in between.
        for (const name of ['bank-a.txt', 'bank-b.txt', 'misc.txt']) {
          await expect(fileRow(page, name)).toHaveAttribute('data-state', 'ready', {
            timeout: TIMEOUTS.LONG,
          })
        }
        // Wherever the sorting put them, the test starts from "Other".
        await page.locator(selectors.notification.success).waitFor({ state: 'hidden' })
      })

      await test.step('Act: move one file to a new group', async () => {
        await fileRow(page, 'bank-a.txt').locator(PROJECTS.fileMove).click()
        await page.locator(PROJECTS.moveNew).click()
        await page.locator(selectors.dialog.promptInput).fill('Statements')
        await page.locator(selectors.dialog.confirmBtn).click()
      })

      await test.step('Assert: the group appears and the page says where the file went', async () => {
        await expect(group(page, 'Statements').locator(PROJECTS.fileItem)).toHaveCount(1, {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(
          page.locator(selectors.notification.success).filter({ hasText: 'Statements' })
        ).toBeVisible()
      })

      await test.step('Act: Undo', async () => {
        await page
          .locator(selectors.notification.success)
          .filter({ hasText: 'Statements' })
          .locator(selectors.notification.action)
          .click()
      })

      await test.step('Assert: the file is back and the empty group is gone', async () => {
        await expect(group(page, 'Statements')).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })
        await expect(fileRow(page, 'bank-a.txt')).toHaveCount(1)
      })

      await test.step('Act: pick two files and move them together', async () => {
        await fileRow(page, 'bank-a.txt').locator(PROJECTS.fileSelect).check()
        await fileRow(page, 'bank-b.txt').locator(PROJECTS.fileSelect).check()
        await expect(page.locator(PROJECTS.selectionBar)).toBeVisible()
        await page.locator(PROJECTS.moveSelected).click()
        await page.locator(PROJECTS.moveNew).click()
        await page.locator(selectors.dialog.promptInput).fill('Statements')
        await page.locator(selectors.dialog.confirmBtn).click()
      })

      await test.step('Assert: both stand in the group, the third does not', async () => {
        const statements = group(page, 'Statements')
        await expect(statements.locator(PROJECTS.fileItem)).toHaveCount(2, {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(
          statements.locator(PROJECTS.fileItem).filter({ hasText: 'misc.txt' })
        ).toHaveCount(0)
        await expect(page.locator(PROJECTS.selectionBar)).toHaveCount(0)
      })

      await test.step('Act: rename the group', async () => {
        await group(page, 'Statements').locator(PROJECTS.fileGroupRename).click()
        await page.locator(selectors.dialog.promptInput).fill('Bank')
        await page.locator(selectors.dialog.confirmBtn).click()
      })

      await test.step('Assert: the new name holds after a reload', async () => {
        await expect(group(page, 'Bank').locator(PROJECTS.fileItem)).toHaveCount(2, {
          timeout: TIMEOUTS.STANDARD,
        })
        await page.reload()
        await page.locator(PROJECTS.tabFiles).filter({ visible: true }).first().click()
        await expect(group(page, 'Bank').locator(PROJECTS.fileItem)).toHaveCount(2, {
          timeout: TIMEOUTS.STANDARD,
        })
      })

      await test.step('Assert: the search keeps the matching row', async () => {
        await page.locator(PROJECTS.filesSearch).fill('misc')
        await expect(page.locator(PROJECTS.fileItem)).toHaveCount(1)
        await page.locator(PROJECTS.filesSearch).fill('')
      })

      await test.step('Assert: no serious axe finding, and the page fits a phone', async () => {
        await axeIn(page, PROJECTS.page, 'project-files')
        await page.setViewportSize({ width: 375, height: 812 })
        await expectNoHorizontalOverflow(page, 'project-files-phone')
        await expect(fileRow(page, 'misc.txt').locator(PROJECTS.fileMove)).toBeVisible()
      })
    })
  })

  test('G30: a web page and an SVG open only in the closed frame; a mail shows no markup', async ({
    page,
    request,
    credentials,
  }) => {
    const HOSTILE = `<script>
      try { parent.document.title = 'PWNED' } catch (e) {}
      try { top.localStorage.setItem('pwned', '1') } catch (e) {}
      try { parent.postMessage({ pwned: true }, '*') } catch (e) {}
      document.body && (document.body.dataset.ran = '1')
    </script>`
    const row = (id: number, name: string, extra: Record<string, unknown> = {}) => ({
      id,
      name,
      kind: 'file',
      state: 'ready',
      reason: null,
      failure: null,
      sourceUrl: null,
      fetchedAt: null,
      size: 100,
      createdAt: 1764000000,
      group: null,
      summary: null,
      origin: 'upload',
      parentId: null,
      attachments: 0,
      mail: null,
      takenAt: null,
      thumbUrl: null,
      sorting: false,
      ...extra,
    })

    await withProject(page, request, credentials, async (projectId) => {
      await test.step('Assert: an upload of .html or .svg is still refused', async () => {
        await page.locator(PROJECTS.filesUploadInput).setInputFiles([
          {
            name: 'page.html',
            mimeType: 'text/html',
            buffer: Buffer.from(`<html>${HOSTILE}</html>`),
          },
          {
            name: 'drawing.svg',
            mimeType: 'image/svg+xml',
            buffer: Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg">${HOSTILE}</svg>`),
          },
        ])
        await expect(page.locator(selectors.notification.error).first()).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(PROJECTS.fileItem)).toHaveCount(0)
      })

      await test.step('Arrange: the project holds a made page, an SVG and a mail', async () => {
        // The server refuses these uploads, so the rows a chat or a mail would leave are answered here.
        await page.route(`**/api/v1/projects/${projectId}/sources`, (route) =>
          route.request().method() === 'GET'
            ? route.fulfill({
                json: {
                  success: true,
                  sources: [
                    row(900001, 'Landing.html', { origin: 'made' }),
                    row(900002, 'logo.svg', { origin: 'made' }),
                    row(900003, 'results.eml', {
                      attachments: 1,
                      mail: {
                        from: '"Dr. Weiss" <weiss@example.org>',
                        date: '2026-12-01T09:30:00+00:00',
                        subject: 'Your results',
                        leftOut: [],
                      },
                    }),
                    row(900004, 'Results.txt', { origin: 'mail', parentId: 900003 }),
                  ],
                },
              })
            : route.continue()
        )
        await page.route('**/api/v1/files/900001/download', (route) =>
          route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><html><body><h1>Landing</h1>${HOSTILE}</body></html>`,
          })
        )
        await page.route('**/api/v1/files/900002/download', (route) =>
          route.fulfill({
            contentType: 'image/svg+xml',
            body: `<svg xmlns="http://www.w3.org/2000/svg"><circle r="5"/>${HOSTILE}</svg>`,
          })
        )
        await page.route('**/api/v1/files/900003/content', (route) =>
          route.fulfill({
            json: {
              id: 900003,
              filename: 'results.eml',
              extracted_text:
                'From: Dr. Weiss <weiss@example.org>\nSubject: Your results\n\n<b>Dear Anna</b><img src=x onerror="document.title=\'PWNED\'">',
            },
          })
        )
        await page.reload()
        await page.locator(PROJECTS.tabFiles).filter({ visible: true }).first().click()
        await expect(page.locator(PROJECTS.fileItem)).toHaveCount(4, { timeout: TIMEOUTS.STANDARD })
      })

      const title = await page.title()

      for (const name of ['Landing.html', 'logo.svg']) {
        await test.step(`Assert: ${name} opens in the closed frame and cannot touch the page`, async () => {
          await fileRow(page, name).locator(PROJECTS.fileOpen).click()
          const frame = page.locator(PROJECTS.pageFrame)
          await expect(frame).toBeVisible({ timeout: TIMEOUTS.STANDARD })
          await expect(frame).toHaveAttribute('sandbox', 'allow-scripts')
          // The page's own script ran, so the checks below are about a live page.
          await expect(page.frameLocator(PROJECTS.pageFrame).locator('[data-ran="1"]')).toHaveCount(
            name.endsWith('.html') ? 1 : 0,
            { timeout: TIMEOUTS.STANDARD }
          )
          expect(await page.title()).toBe(title)
          expect(await page.evaluate(() => window.localStorage.getItem('pwned'))).toBeNull()
          await page.locator(PROJECTS.pageClose).click()
          await expect(frame).toHaveCount(0)
        })
      }

      await test.step('Assert: the mail shows its sender, its attachment and plain text', async () => {
        const mail = fileRow(page, 'Dr. Weiss: Your results')
        await expect(mail.locator(PROJECTS.fileMeta)).toContainText(/attachment/i)
        await expect(fileRow(page, 'Results.txt').locator(PROJECTS.fileMeta)).toContainText(
          'Dr. Weiss'
        )
        await mail.locator(PROJECTS.fileOpen).click()
        const preview = page.locator(PROJECTS.filePreview)
        await expect(preview.locator(PROJECTS.mailHead)).toContainText('Your results')
        await expect(preview.locator(PROJECTS.mailAttachment)).toHaveText('Results.txt')
        await expect(preview.locator(PROJECTS.mailBody)).toContainText('<b>Dear Anna</b>')
        await expect(
          preview.locator(`${PROJECTS.mailBody} b, ${PROJECTS.mailBody} img`)
        ).toHaveCount(0)
        expect(await page.title()).toBe(title)
        await page.locator(PROJECTS.filePreviewClose).click()
        await expect(preview).toHaveCount(0)
      })
    })
  })
})
