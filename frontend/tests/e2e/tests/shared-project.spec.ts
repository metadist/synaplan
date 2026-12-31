import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { deleteUser, getAuthHeaders, provisionUser } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'
import { groupOf, nameAccount, openAs } from '../helpers/people'
import { withNewProject } from '../helpers/projects'

/**
 * J-PJ-20: the owner invites people to a project, with the chats so far. A
 * member finds it in the list with a dot, sees only what they may use,
 * writes in a shared chat and stays in it, shares a chat of their own and takes
 * it back, adds a file, which the owner can only take out, and leaves. A group is removed as
 * a whole, and a page that is open then says so and keeps what was typed.
 */

const PROJECTS = selectors.projects
const SHARE = selectors.share
const PASSWORD = 'MemberE2E-2026!'

test.describe('@ci A project with several people', () => {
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

  test('invite, find, write, leave, and losing access', async ({ browser, request }) => {
    test.setTimeout(TIMEOUTS.EXTREME * 3)
    const at = test.info().parallelIndex
    const stamp = `${Date.now()}-${at}`
    const ana = { user: `ana-pj-${stamp}@synaplan.test`, pass: PASSWORD }
    const ben = { user: `ben-pj-${stamp}@synaplan.test`, pass: PASSWORD }
    const anaName = `Anna${at} Tester`
    const benName = `Benno${at} Tester`
    const team = `Crew ${stamp}`

    await test.step('Arrange: two accounts in one group', async () => {
      for (const [account, first] of [
        [ana, `Anna${at}`],
        [ben, `Benno${at}`],
      ] as const) {
        await provisionUser(request, { email: account.user, password: account.pass, level: 'PRO' })
        accounts.push(account.user)
        await nameAccount(request, account, first)
      }
      groupId = await groupOf(request, team, accounts)
    })

    await withNewProject(request, ana, `Shared house ${stamp}`, async (projectId) => {
      const headers = await getAuthHeaders(request, ana)
      const created = await request.post(`${getApiUrl()}/api/v1/projects/${projectId}/chats`, {
        headers,
        data: {},
      })
      expect(created.ok(), await created.text()).toBeTruthy()
      const chatId = ((await created.json()) as { chat: { id: number } }).chat.id
      const page = `/projects/${projectId}`
      const owner = await openAs(browser, ana)
      const member = await openAs(browser, ben)

      const invite = async (name: string, kind: 'user' | 'group', withChats: boolean) => {
        await owner.locator(PROJECTS.invite).click()
        const dialog = owner.locator(SHARE.iamShareModal)
        await expect(dialog).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(dialog.locator(SHARE.iamConsequence)).toContainText('shares no further chat')
        if (withChats) await dialog.locator(PROJECTS.inviteChats).check()
        // As people type it: in small letters, first and last name.
        await dialog.locator(SHARE.iamSubjectSearch).fill(name.toLowerCase())
        await owner
          .locator(kind === 'group' ? SHARE.iamSubjectGroup : SHARE.iamSubjectUser, {
            hasText: name,
          })
          .first()
          .click()
        await dialog.locator(SHARE.iamShareConfirm).click()
        await expect(dialog.locator(SHARE.iamShareRow)).toHaveCount(1, {
          timeout: TIMEOUTS.STANDARD,
        })
        await owner.locator(SHARE.iamShareClose).click()
      }

      try {
        await test.step('Act: the owner writes, and invites one person with the chats so far', async () => {
          await owner.goto(`${page}?chat=${chatId}`)
          const chat = new ChatHelper(owner)
          await chat.waitForAnswer(await chat.sendMessage(`Which tiles ${stamp}`))
          await owner.locator(PROJECTS.tabPeople).click()
          await invite(benName, 'user', true)
          await expect(owner.locator(PROJECTS.people)).toContainText(benName, {
            timeout: TIMEOUTS.STANDARD,
          })
        })

        await test.step('Assert: the member finds it with a dot that goes once it is open', async () => {
          await member.goto('/')
          const row = member.locator(PROJECTS.sidebarList).locator('li').first()
          await expect(row.locator(PROJECTS.sidebarFrom)).toContainText(anaName, {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await expect(row.locator(PROJECTS.sidebarNewDot)).toBeVisible()
          await row.locator('a').first().click()
          await expect(member.locator(PROJECTS.from)).toContainText(anaName, {
            timeout: TIMEOUTS.STANDARD,
          })
          await expect(row.locator(PROJECTS.sidebarNewDot)).toHaveCount(0)
        })

        await test.step('Assert: what only the owner may do is not there', async () => {
          await member.locator(PROJECTS.tabFiles).click()
          await expect(member.locator(PROJECTS.filesShared)).toBeVisible()
          await expect(member.locator(PROJECTS.fileRemove)).toHaveCount(0)
          // The chat is the owner's: whether others see it is not the member's to say.
          await expect(member.locator(PROJECTS.chatAudience)).toHaveCount(0)
          await member.locator(PROJECTS.tabPeople).click()
          await expect(member.locator(PROJECTS.people)).toContainText(anaName)
          await expect(member.locator(PROJECTS.invite)).toHaveCount(0)
          await expect(member.locator(PROJECTS.personRemove)).toHaveCount(0)
        })

        await test.step('Act and assert: after writing in the shared chat the member stays in it', async () => {
          await member.goto(`${page}?chat=${chatId}`)
          const chat = new ChatHelper(member)
          await expect(member.getByText(`Which tiles ${stamp}`).first()).toBeVisible({
            timeout: TIMEOUTS.VERY_LONG,
          })
          await chat.waitForAnswer(await chat.sendMessage(`@AI The grey ones ${stamp}`))
          await expect(member).toHaveURL(new RegExp(`chat=${chatId}`))
          await expect(member.getByText(`Which tiles ${stamp}`).first()).toBeVisible()
          await member.goto(`/?chat=${chatId}`)
          await expect(member.getByText(`The grey ones ${stamp}`).first()).toBeVisible({
            timeout: TIMEOUTS.VERY_LONG,
          })
        })

        await test.step('Act and assert: a member shares a chat of their own and takes it back', async () => {
          const asBen = await getAuthHeaders(request, ben)
          const made = await request.post(`${getApiUrl()}/api/v1/projects/${projectId}/chats`, {
            headers: asBen,
            data: { title: `Paint ${stamp}` },
          })
          expect(made.ok(), await made.text()).toBeTruthy()
          const own = ((await made.json()) as { chat: { id: number } }).chat.id
          const listed = owner.locator(PROJECTS.chatMenu).getByText(`Paint ${stamp}`)
          await owner.goto(`${page}?chat=${chatId}`)
          await owner.locator(PROJECTS.chatSwitch).click()
          await expect(owner.locator(PROJECTS.chatMenu)).toBeVisible()
          await expect(listed).toHaveCount(0)
          await owner.keyboard.press('Escape')

          const setShared = async (now: string) => {
            await member.locator(PROJECTS.chatAudience).click()
            await member.locator(PROJECTS.chatShareToggle).click()
            await member.locator(selectors.dialog.confirmBtn).click()
            await expect(member.locator(PROJECTS.chatAudience)).toHaveText(now, {
              timeout: TIMEOUTS.STANDARD,
            })
          }
          await member.goto(`${page}?chat=${own}`)
          await expect(member.locator(PROJECTS.chatAudience)).toHaveText('Only you', {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await setShared('Shared')
          // The list is read again each time it opens.
          await owner.locator(PROJECTS.chatSwitch).click()
          await expect(listed).toBeVisible({ timeout: TIMEOUTS.STANDARD })
          await listed.click()
          await expect(owner).toHaveURL(new RegExp(`chat=${own}`))
          await expect(owner.locator(PROJECTS.chatAudience)).toHaveCount(0)
          await owner.locator(selectors.chat.textInput).fill(`Half a sentence ${stamp}`)

          await setShared('Only you')
          // It is closed to the owner, who goes on in another chat with the text.
          await expect(owner).not.toHaveURL(new RegExp(`chat=${own}`), {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await expect(owner.locator(selectors.chat.textInput)).toHaveValue(
            `Half a sentence ${stamp}`,
            { timeout: TIMEOUTS.STANDARD }
          )
          await owner.locator(selectors.chat.textInput).fill('')
        })

        await test.step('Act and assert: the owner takes a file of the member out, and it is not deleted', async () => {
          const asBen = await getAuthHeaders(request, ben)
          const added = await request.post(`${getApiUrl()}/api/v1/projects/${projectId}/sources`, {
            headers: asBen,
            data: { type: 'text', title: `Colours ${stamp}`, text: 'Grey and white.' },
          })
          expect(added.ok(), await added.text()).toBeTruthy()
          await member.goto(`${page}?tab=files`)
          await expect(member.locator(PROJECTS.fileRemove)).toHaveCount(1, {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await owner.goto(`${page}?tab=files`)
          const row = owner.locator(PROJECTS.fileRow, { hasText: `Colours ${stamp}` })
          await expect(row.locator(PROJECTS.fileMeta)).toContainText(`added by ${benName}`, {
            timeout: TIMEOUTS.VERY_LONG,
          })
          await row.locator(PROJECTS.fileRemove).click()
          await expect(owner.getByText(`stays in the files of ${benName}`)).toBeVisible()
          await owner.locator(selectors.dialog.confirmBtn).click()
          await expect(row).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })
          const kept = await request.get(`${getApiUrl()}/api/v1/files`, { headers: asBen })
          expect(await kept.text()).toContain(`Colours ${stamp}`)
        })

        await test.step('Act and assert: the member leaves', async () => {
          await member.goto(page)
          await member.locator(PROJECTS.tabPeople).click()
          await member.locator(PROJECTS.leave).click()
          await expect(member.getByText('private chats go along').first()).toBeVisible()
          await member.locator(selectors.dialog.confirmBtn).click()
          await expect(member).not.toHaveURL(new RegExp(projectId), { timeout: TIMEOUTS.STANDARD })
          await expect(member.locator(`a[href="${page}"]`)).toHaveCount(0)
        })

        await test.step('Act and assert: a group is removed while its member types', async () => {
          await owner.reload()
          await owner.locator(PROJECTS.tabPeople).click()
          await invite(team, 'group', false)
          await expect(owner.locator(PROJECTS.people)).toContainText(team)
          await member.goto(page)
          await member.locator(PROJECTS.tabPeople).click()
          await expect(member.locator('[data-testid="text-project-by-group"]')).toContainText(
            team,
            {
              timeout: TIMEOUTS.STANDARD,
            }
          )
          await expect(member.locator(PROJECTS.leave)).toHaveCount(0)
          await member.locator(selectors.chat.textInput).fill(`Not sent yet ${stamp}`)

          await owner.locator(PROJECTS.groupRemove).click()
          await owner.locator(selectors.dialog.confirmBtn).click()
          await expect(owner.locator(PROJECTS.people)).toHaveCount(0, {
            timeout: TIMEOUTS.STANDARD,
          })
          // What a person who comes back to the window causes.
          await member.evaluate(() => document.dispatchEvent(new Event('visibilitychange')))
          await expect(member.locator(PROJECTS.lost)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
          await expect(member.locator(PROJECTS.lostTyped)).toContainText(`Not sent yet ${stamp}`)
        })
      } finally {
        await owner.context().close()
        await member.context().close()
      }
    })
  })
})
