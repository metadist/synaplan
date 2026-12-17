import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { assertStreamSucceeded } from '../helpers/stream'
import { TIMEOUTS } from '../config/config'

/**
 * A request with several parts in the web chat.
 *
 * The web chat runs every turn as a run (the chat loop), so a request the
 * classifier would hand to the task planner is answered by the run itself:
 * no task-plan bubble, one answer. The planner and its task cards stay for
 * agents, the widget, saved tasks and an install that pins `LOOP_ENABLED=0`;
 * the planner is covered by the backend tests.
 *
 * The message is intentionally long (> 280 chars) so it bypasses the
 * classifier fast-path and goes through AI sorting, which is what would
 * trigger the planner on the classic path.
 */
const MULTITASK_PROMPT =
  'Please summarize the following note for me and then translate that summary into German ' +
  'so I can share it with my colleagues in Berlin. The note is about our quarterly planning ' +
  'meeting where we discussed the product roadmap, the budget, the hiring plans, and the ' +
  'marketing strategy for the next two quarters.'

test.describe('@ci @multitask Multi-task routing', () => {
  test('a request with several parts is answered by one run, without task cards', async ({
    page,
  }) => {
    await openApp(page)
    const chat = new ChatHelper(page)

    await test.step('Arrange: start a new chat', async () => {
      await chat.startNewChat()
      // Sanity: the prompt must be long enough to bypass the fast-path.
      expect(MULTITASK_PROMPT.length).toBeGreaterThan(280)
    })

    const previousCount = await chat.sendMessage(MULTITASK_PROMPT)

    const bubble = chat.conversationBubbles().nth(previousCount)
    await bubble.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })

    await test.step('Assert: the turn finishes with an answer and no task plan', async () => {
      await assertStreamSucceeded(bubble, TIMEOUTS.LONG)
      const answerText = bubble.locator(selectors.chat.messageText)
      await answerText.first().waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      expect((await answerText.first().innerText()).trim().length).toBeGreaterThan(0)
      await expect(bubble.locator(selectors.multitask.plan)).toHaveCount(0)
    })

    await test.step('Assert: the answer is still there after a page reload', async () => {
      await chat.reload()
      const reloadedBubble = chat.conversationBubbles().nth(previousCount)
      await reloadedBubble.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await expect(reloadedBubble.locator(selectors.chat.messageText).first()).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(reloadedBubble.locator(selectors.multitask.plan)).toHaveCount(0)
    })
  })

  /**
   * QA feedback PR #1076: a DAG turn with a web_search node must produce
   * the Sources (N) dropdown just like a single-task web search does.
   *
   * Requires BraveSearch to be configured (BRAVE_SEARCH_API_KEY set).
   * Tagged @noci so it is excluded from the CI grep (the enclosing describe
   * is @ci, which Playwright would otherwise match on the full title) — run
   * locally with a configured BraveSearch env. The TestProvider recognises
   * the "websearch:" prefix and returns the web_search + chat plan, but the
   * actual search (and thus the Sources dropdown) needs a real Brave key.
   */
  test('@webSearch @noci Sources dropdown appears after a DAG web-search turn (PR #1076)', async ({
    page,
  }) => {
    await openApp(page)
    const chat = new ChatHelper(page)

    await test.step('Arrange: start a new chat', async () => {
      await chat.startNewChat()
    })

    const previousCount = await chat.conversationBubbles().count()

    await test.step('Act: send a DAG web-search prompt', async () => {
      // The "websearch:" prefix triggers the TestProvider web_search+chat plan.
      await page
        .locator(selectors.chat.textInput)
        .fill(
          'websearch: What are the latest developments in AI agents? ' +
            'Please summarise the most recent news from this year 2026.'
        )
      await page.locator(selectors.chat.sendBtn).click()
    })

    const bubble = chat.conversationBubbles().nth(previousCount)
    await bubble.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })

    await test.step('Assert: task-plan cards appear with web_search card', async () => {
      const plan = bubble.locator(selectors.multitask.plan)
      await plan.waitFor({ state: 'visible', timeout: TIMEOUTS.LONG })
      await bubble
        .locator(selectors.multitask.card(1))
        .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: turn completes successfully', async () => {
      await assertStreamSucceeded(bubble, TIMEOUTS.VERY_LONG)
    })

    await test.step('Assert: Sources dropdown is visible (QA feedback #1076)', async () => {
      await expect(bubble.locator(selectors.chat.sourcesToggle)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })

    await test.step('Assert: Sources dropdown still visible after reload', async () => {
      await chat.reload()
      const reloadedBubble = chat.conversationBubbles().nth(previousCount)
      await reloadedBubble.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await expect(reloadedBubble.locator(selectors.chat.sourcesToggle)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })

  /**
   * Issue #1070 acceptance, on a run: a turn with voice reply must show the
   * audio player BOTH live (without a reload) and after a page reload.
   */
  test('voice reply audio is visible live and after reload (#1070)', async ({ page }) => {
    await openApp(page)
    const chat = new ChatHelper(page)

    const openPlusMenu = async () => {
      const panel = page.locator(selectors.chat.plusPanel)
      if (await panel.isVisible()) return
      const toggle = page.locator(selectors.chat.plusToggle)
      await expect(toggle).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(async () => {
        if (await panel.isVisible()) return
        await toggle.click()
        await expect(panel).toBeVisible({ timeout: 2000 })
      }).toPass({ timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(selectors.chat.attachBtn)).toBeVisible({
        timeout: TIMEOUTS.SHORT,
      })
    }

    await test.step('Arrange: start a new chat and enable voice reply', async () => {
      await chat.startNewChat()
      await openPlusMenu()
      await page.locator(selectors.chat.toolsToggle).click()
      await page
        .locator(selectors.chat.toolsPanel)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await expect(page.locator(selectors.chat.toolVoiceReply)).toBeVisible({
        timeout: TIMEOUTS.SHORT,
      })
      await page.locator(selectors.chat.toolVoiceReply).click()
      await expect(page.locator(selectors.chat.toolsActiveBadge)).toBeVisible({
        timeout: TIMEOUTS.SHORT,
      })
      // Close the "+" menu (and the nested Tools panel with it).
      await page.locator(selectors.chat.plusToggle).click()
      await page
        .locator(selectors.chat.plusPanel)
        .waitFor({ state: 'hidden', timeout: TIMEOUTS.SHORT })
    })

    const previousCount = await chat.conversationBubbles().count()

    await test.step('Act: send the prompt with voice reply on', async () => {
      await page.locator(selectors.chat.textInput).fill(MULTITASK_PROMPT)
      await page.locator(selectors.chat.sendBtn).click()
    })

    const bubble = chat.conversationBubbles().nth(previousCount)
    await bubble.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })

    await test.step('Assert: the turn completes', async () => {
      await assertStreamSucceeded(bubble, TIMEOUTS.VERY_LONG)
    })

    await test.step('Assert: the audio player is visible WITHOUT a reload', async () => {
      await bubble
        .locator(selectors.chat.messageAudio)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: the audio player is still visible after a reload', async () => {
      await chat.reload()
      const reloadedBubble = chat.conversationBubbles().nth(previousCount)
      await reloadedBubble.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await reloadedBubble
        .locator(selectors.chat.messageAudio)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
    })
  })
})
