import type { Browser, Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { deleteUser, getAuthHeaders, openApp, provisionUser } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, URLS, getApiUrl } from '../config/config'
import { withNewProject } from '../helpers/projects'

/**
 * J-PJ-6: the owner lets a second person write in a chat of a project. Both
 * write, each sees who wrote and whom an answer is for, without a reload, and
 * only their own messages can be changed. Taking the right away ends it.
 * J-PJ-28: what they write to each other gets no answer; `@AI` or a reply to
 * an answer does.
 * The chat is shared with a group both are in: finding single people by name
 * ships off.
 * The switch ships off; the test environment pins it on (backend/.env.test).
 */

const SHARE = selectors.share
const TOGETHER = selectors.writingTogether
const PASSWORD = 'WriterE2E-2026!'

type Request = Parameters<typeof getAuthHeaders>[0]

async function nameAccount(
  request: Request,
  account: { user: string; pass: string },
  first: string
) {
  const headers = await getAuthHeaders(request, account)
  const saved = await request.patch(`${getApiUrl()}/api/v1/profile`, {
    headers,
    data: { firstName: first, lastName: 'Tester' },
  })
  expect(saved.ok(), await saved.text()).toBeTruthy()
}

async function groupOf(request: Request, name: string, emails: string[]): Promise<number> {
  const headers = await getAuthHeaders(request, CREDENTIALS.getAdminCredentials())
  const admin = `${getApiUrl()}/api/v1/admin`
  const created = await request.post(`${admin}/groups`, {
    headers,
    data: { name, description: '' },
  })
  expect(created.ok(), await created.text()).toBeTruthy()
  const id = ((await created.json()) as { group: { id: number } }).group.id
  for (const email of emails) {
    const found = await request.get(`${admin}/users?search=${encodeURIComponent(email)}`, {
      headers,
    })
    const { users } = (await found.json()) as { users: { id: number; email: string }[] }
    const userId = users.find((user) => user.email === email)?.id
    const joined = await request.put(`${admin}/groups/${id}/members/${userId}`, {
      headers,
      data: { role: 'member' },
    })
    expect(joined.ok(), await joined.text()).toBeTruthy()
  }
  return id
}

async function openAs(browser: Browser, account: { user: string; pass: string }): Promise<Page> {
  const context = await browser.newContext({ baseURL: URLS.BASE_URL })
  await context.addInitScript(() => localStorage.setItem('sh', '1'))
  const signedIn = await context.request.post(`${getApiUrl()}/api/v1/auth/login`, {
    data: { email: account.user, password: account.pass },
  })
  expect(signedIn.ok()).toBeTruthy()
  return context.newPage()
}

/** The owner is a fresh account, so this chat is the only one in the list. */
async function openShareDialog(page: Page) {
  await page.goto('/chats')
  await page.locator(SHARE.browserShareBtn).first().click()
  const dialog = page.locator(SHARE.iamShareModal)
  await expect(dialog).toBeVisible({ timeout: TIMEOUTS.STANDARD })
  return dialog
}

const bubbleOf = (page: Page, text: string) =>
  page.locator(selectors.chat.messageContainer).filter({ hasText: text })

test.describe('@ci Writing together in a project chat', () => {
  let accounts: string[] = []
  let groupId: number | undefined

  test.afterEach(async ({ request }) => {
    if (groupId !== undefined) {
      const headers = await getAuthHeaders(request, CREDENTIALS.getAdminCredentials())
      await request.delete(`${getApiUrl()}/api/v1/admin/groups/${groupId}`, { headers })
      groupId = undefined
    }
    for (const email of accounts) {
      await deleteUser(request, email, CREDENTIALS.getAdminCredentials())
    }
    accounts = []
  })

  test('two people write, each sees who wrote and whom an answer is for', async ({
    browser,
    request,
  }) => {
    // Two cold starts and four answers do not fit the default under shard load.
    test.setTimeout(TIMEOUTS.EXTREME * 3)
    const stamp = `${Date.now()}-${test.info().parallelIndex}`
    const ana = { user: `ana-${stamp}@synaplan.test`, pass: PASSWORD }
    const ben = { user: `ben-${stamp}@synaplan.test`, pass: PASSWORD }

    const team = `Team ${stamp}`

    await test.step('Arrange: two accounts with names', async () => {
      for (const [account, first] of [
        [ana, `Ana${test.info().parallelIndex}`],
        [ben, `Ben${test.info().parallelIndex}`],
      ] as const) {
        await provisionUser(request, { email: account.user, password: account.pass, level: 'PRO' })
        accounts.push(account.user)
        await nameAccount(request, account, first)
      }
    })
    await test.step('Arrange: a group with both', async () => {
      groupId = await groupOf(request, team, accounts)
    })
    const anaName = `Ana${test.info().parallelIndex} Tester`
    const benName = `Ben${test.info().parallelIndex} Tester`

    await withNewProject(request, ana, `Kitchen ${stamp}`, async (projectId) => {
      const created = await request.post(`${getApiUrl()}/api/v1/projects/${projectId}/chats`, {
        headers: await getAuthHeaders(request, ana),
        data: {},
      })
      expect(created.ok(), await created.text()).toBeTruthy()
      const chatId = ((await created.json()) as { chat: { id: number } }).chat.id
      const owner = await openAs(browser, ana)
      const writer = await openAs(browser, ben)

      try {
        await test.step('Act: the owner writes the first message', async () => {
          await openApp(owner)
          await owner.goto(`/?chat=${chatId}`)
          const chat = new ChatHelper(owner)
          await chat.waitForAnswer(await chat.sendMessage(`First question ${stamp}`))
          await expect(owner.locator(TOGETHER.author)).toHaveCount(0)
          await expect(owner.locator(TOGETHER.replyTo)).toHaveCount(0)
        })

        await test.step('Act: the owner lets the second person write', async () => {
          const dialog = await openShareDialog(owner)
          await dialog.locator(SHARE.iamPermission).first().click()
          await dialog.locator(SHARE.iamPermissionLevel('edit')).click()
          await expect(dialog.locator(SHARE.iamConsequence)).toBeVisible()
          await dialog.locator(SHARE.iamSubjectSearch).fill(team)
          await owner.locator(SHARE.iamSubjectGroup).first().click()
          await dialog.locator(SHARE.iamShareConfirm).click()
          await expect(dialog.locator(SHARE.iamShareRow)).toHaveCount(1, {
            timeout: TIMEOUTS.STANDARD,
          })
          await owner.goto(`/?chat=${chatId}`)
          await expect(bubbleOf(owner, `First question ${stamp}`).first()).toBeVisible({
            timeout: TIMEOUTS.VERY_LONG,
          })
        })

        await test.step('Assert: the second person sees who wrote', async () => {
          await writer.goto(`/?chat=${chatId}`)
          const first = bubbleOf(writer, `First question ${stamp}`).first()
          await expect(first.locator(TOGETHER.author)).toHaveText(anaName, {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await expect(first.locator(TOGETHER.editMessage)).toHaveCount(0)
          await expect(writer.locator(TOGETHER.replyTo).first()).toContainText(anaName)
          await expect(writer.locator(TOGETHER.line)).toBeVisible()
        })

        await test.step('Act and assert: their message and answer reach the owner without a reload', async () => {
          const chat = new ChatHelper(writer)
          await chat.waitForAnswer(await chat.sendMessage(`@AI Second question ${stamp}`))
          await expect(
            bubbleOf(writer, `Second question ${stamp}`).first().locator(TOGETHER.editMessage)
          ).toBeVisible()

          const second = bubbleOf(owner, `Second question ${stamp}`).first()
          await expect(second.locator(TOGETHER.author)).toHaveText(benName, {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await expect(second.locator(TOGETHER.editMessage)).toHaveCount(0)
          await expect(owner.locator(TOGETHER.replyTo).last()).toContainText(benName, {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await expect(owner.getByText(ben.user)).toHaveCount(0)
        })

        await test.step('Act and assert: what one tells the other gets no answer', async () => {
          await expect(writer.locator(TOGETHER.askAiHint)).toBeVisible()
          const answers = await new ChatHelper(writer).conversationBubbles().count()
          await new ChatHelper(writer).sendMessage(`I call the notary ${stamp}`)
          const said = bubbleOf(writer, `I call the notary ${stamp}`).first()
          await expect(said.locator(TOGETHER.editMessage)).toBeVisible({
            timeout: TIMEOUTS.VERY_LONG,
          })
          await expect(bubbleOf(owner, `I call the notary ${stamp}`).first()).toBeVisible({
            timeout: TIMEOUTS.VERY_LONG,
          })
          await expect(new ChatHelper(writer).conversationBubbles()).toHaveCount(answers)
          await expect(new ChatHelper(owner).conversationBubbles()).toHaveCount(answers)
        })

        await test.step('Act and assert: "@" lists the AI and the other person, never an address', async () => {
          const input = owner.locator(selectors.chat.textInput)
          await input.fill('@')
          const targets = owner.locator(TOGETHER.mentionTarget)
          await expect(targets).toHaveCount(2, { timeout: TIMEOUTS.STANDARD })
          await expect(targets.nth(1)).toContainText(benName)
          await expect(targets.filter({ hasText: ben.user })).toHaveCount(0)
          await input.press('Enter')
          await expect(input).toHaveValue('@AI ')
          await input.fill('')
        })

        await test.step('Act and assert: a reply to an answer is answered without the AI being named', async () => {
          const chat = new ChatHelper(owner)
          await owner.locator(TOGETHER.replyToAnswer).last().click()
          await expect(owner.locator(selectors.chat.textInput)).toBeFocused()
          await chat.waitForAnswer(await chat.sendMessage(`And the second one ${stamp}`))
          await expect(owner.locator(TOGETHER.replyTo).last()).toContainText(anaName)
        })

        await test.step('Act and assert: without the right the chat closes for them', async () => {
          const dialog = await openShareDialog(owner)
          await dialog.locator(SHARE.iamShareRemove).first().click()
          await owner.locator(selectors.dialog.confirmBtn).click()
          await expect(dialog.locator(SHARE.iamShareRow)).toHaveCount(0, {
            timeout: TIMEOUTS.STANDARD,
          })
          await expect(bubbleOf(writer, `Second question ${stamp}`)).toHaveCount(0, {
            timeout: TIMEOUTS.VERY_LONG,
          })
        })
      } finally {
        await owner.context().close()
        await writer.context().close()
      }
    })
  })
})
