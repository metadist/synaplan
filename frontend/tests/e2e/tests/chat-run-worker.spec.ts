import { readFileSync } from 'node:fs'
import { expect, test } from '../test-setup'
import { TIMEOUTS } from '../config/config'
import { PROMPTS } from '../config/test-data'
import { openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { selectors } from '../helpers/selectors'

/**
 * A chat answer made in steps, on the way it takes on every install: the web
 * server makes the first model call and hands over, a worker takes the next
 * step from Redis, calls the tool and writes the answer.
 *
 * Runs only on docker-compose.worker.yml. The other test stacks have no
 * worker, so there a run is over before the page sees it. How the page draws
 * a run is covered by chat-run-steps.spec.ts; what happens when a worker or
 * Redis fails is covered by PHPUnit.
 *
 * The test model calls the tool a `TOOLTEST:<tool>:<arguments>` message names
 * and then answers with the tool's result, which names the file and ends with
 * its id. On this stack the worker writes ten characters a second, so the
 * longer the file's name, the longer a run is at work.
 */
const createDocument = (filename: string, content: string): string =>
  `TOOLTEST:create_document:${JSON.stringify({ filename, format: 'txt', content })}`

const WHOLE_ANSWER = /^\s*Tool result received:.*file_id \d+\s*$/s

test.describe('@ci @worker A chat run on a worker', () => {
  test('a run goes on while the page reloads, and its answer is there once', async ({ page }) => {
    const chat = new ChatHelper(page)
    const content = `The harbour opens at seven. ${Date.now()}`

    await test.step('Arrange: a run that works', async () => {
      await openApp(page)
      await chat.startNewChat()
      // About eleven seconds of writing: longer than a reload takes.
      await chat.sendMessage(
        createDocument('the opening hours of the harbour in the winter', content)
      )
      await expect(page.locator(selectors.chat.runSteps)).toHaveAttribute(
        'data-status',
        'running',
        {
          timeout: TIMEOUTS.VERY_LONG,
        }
      )
    })

    await test.step('Act: leave the page while the run works', async () => {
      await chat.reload()
    })

    await test.step('Assert: the run ends with its answer and one file', async () => {
      await expect(page.locator(selectors.chat.runSteps)).toHaveAttribute(
        'data-status',
        'completed',
        { timeout: TIMEOUTS.VERY_LONG }
      )
      await expect(page.locator(selectors.chat.messageFileDownload)).toHaveCount(1, {
        timeout: TIMEOUTS.LONG,
      })
    })

    await test.step('Assert: answer and file are stored', async () => {
      await chat.reload()
      const answer = chat.conversationBubbles().locator(selectors.chat.messageText)
      await expect(answer).toHaveText(WHOLE_ANSWER, { timeout: TIMEOUTS.LONG })
      expect((await answer.innerText()).match(/Tool result received/g)).toHaveLength(1)
      await expect(page.locator(selectors.chat.messageFileDownload)).toHaveCount(1)

      const downloading = page.waitForEvent('download')
      await page.locator(selectors.chat.messageFileDownload).click()
      const file = await (await downloading).path()
      expect(readFileSync(file, 'utf8').trim()).toBe(content)
    })
  })

  test('Stop ends the step a worker is in, and the chat goes on', async ({ page }) => {
    const chat = new ChatHelper(page)
    const runSteps = page.locator(selectors.chat.runSteps)
    // The composer is empty: the button is enabled only while it is Stop.
    const stop = page.locator(selectors.chat.sendBtn)

    await test.step('Arrange: a worker writes the answer', async () => {
      await openApp(page)
      await chat.startNewChat()
      // About fifteen seconds of writing.
      const filename = 'a long name for a short note '.repeat(3).trim().slice(0, 80)
      await chat.sendMessage(createDocument(filename, 'Short.'))
      await expect(page.locator(selectors.chat.runTool)).toBeVisible({
        timeout: TIMEOUTS.VERY_LONG,
      })
      await expect(runSteps).toHaveAttribute('data-status', 'running')
    })

    await test.step('Act: press Stop', async () => {
      await stop.click()
    })

    await test.step('Assert: the run is stopped, also on the server', async () => {
      await expect(runSteps).toHaveAttribute('data-status', 'stopped', {
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(stop).toBeDisabled({ timeout: TIMEOUTS.LONG })
      await chat.reload()
      await expect(runSteps).toHaveAttribute('data-status', 'stopped', { timeout: TIMEOUTS.LONG })
    })

    await test.step('Assert: the next message gets its answer', async () => {
      await expect(stop).toBeDisabled({ timeout: TIMEOUTS.LONG })
      const previousCount = await chat.sendMessage(PROMPTS.CHAT_SMOKE)
      expect(await chat.waitForAnswer(previousCount)).not.toBe('')
    })
  })
})
