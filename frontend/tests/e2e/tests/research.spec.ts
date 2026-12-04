import { readFile } from 'node:fs/promises'
import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { login, openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import {
  bindResearchModel,
  setResearchEnabled,
  unbindResearchModel,
  type ResearchModel,
} from '../helpers/research'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS } from '../config/config'

/**
 * Research on the running stack; nothing of ours is stubbed. In the test
 * environment the test model answers every research step
 * (TestResearchStages), the search answers from
 * backend/tests/Fixtures/research/search and the page it reads is a fixture
 * page, so a run about the EU artificial intelligence act ends in a report
 * that cites https://fixture.synaplan.test/ai-act.html. The run's units go
 * through the sync transport, so the run is done when the request that
 * started it answers.
 *
 * "Latest news: …" is a question the test sorter keeps short (a lookup), and
 * the research brief takes the topic after the colon. "Research this: …" is
 * one it hands to research.
 *
 * The report is reached through Look deeper. When the chat starts the run on
 * its own, the run here is finished before the chat stores the reply the
 * report should fill, so the report lands in a reply of its own beside the
 * notice; production runs on a worker and fills the notice.
 */

const LOOKUP = 'Latest news: EU artificial intelligence act'
const RESEARCH = 'Research this: EU artificial intelligence act'
const TOPIC = 'EU artificial intelligence act'
const FINDING = 'Article 53 of Regulation 2024/1689'
const SOURCE_TITLE = 'Regulation 2024/1689'
const SOURCE_HOST = 'fixture.synaplan.test'
const SOURCE_URL = 'https://fixture.synaplan.test/ai-act.html'
const CAPABILITIES_PATH = '/api/v1/research/capabilities'

test.describe('@ci @research A research question becomes a report with a source', () => {
  let model: ResearchModel | undefined

  test.beforeEach(async ({ page, request }) => {
    await page.addInitScript(() => localStorage.setItem('language', 'en'))
    model = await bindResearchModel(request)
  })

  test.afterEach(async ({ request }) => {
    if (model) await unbindResearchModel(request, model)
    model = undefined
  })

  test('Look deeper turns a short answer into a report that cites the page it read, survives a reload and downloads', async ({
    page,
  }) => {
    const chat = new ChatHelper(page)

    await test.step('Arrange: a short answer to a news question', async () => {
      await openApp(page)
      await chat.startNewChat()
      const previousCount = await chat.sendMessage(LOOKUP)
      await chat.waitForAnswer(previousCount)
    })

    await test.step('Act: look deeper', async () => {
      await page.locator(selectors.research.lookDeeper).click()
    })

    await test.step('Assert: a new reply is the report, and its citation leads to the page', async () => {
      const reply = chat.conversationBubbles().nth(1)
      await expect(reply.locator(selectors.research.turn)).toHaveAttribute(
        'data-status',
        'complete',
        { timeout: TIMEOUTS.VERY_LONG }
      )
      await expect(reply.locator(selectors.chat.messageText)).toContainText(FINDING)
      await reply.locator(selectors.chat.citation).click()
      await expect(reply.locator(selectors.chat.sourcesList)).toBeVisible()
      await expect(reply.locator(selectors.chat.sourcesList)).toContainText(SOURCE_HOST)
    })

    await test.step('Assert: the steps show what the run did', async () => {
      const turn = chat.conversationBubbles().nth(1).locator(selectors.research.turn)
      await turn.locator(selectors.research.stepsToggle).click()
      for (const phase of ['understand', 'plan', 'gather', 'write', 'check'] as const) {
        await expect
          .soft(turn.locator(selectors.research.phase(phase)))
          .toHaveAttribute('data-state', 'done')
      }
      const gather = turn.locator(selectors.research.phase('gather'))
      await expect(gather.locator(selectors.research.phaseSummary)).toContainText('1 source read')
      await gather.locator(selectors.research.phaseToggle).click()
      await expect(gather.locator(selectors.research.steps)).toContainText(TOPIC)
      await expect(gather.locator(selectors.research.steps)).toContainText(SOURCE_TITLE)
      await expect(
        turn.locator(selectors.research.phase('check')).locator(selectors.research.phaseSummary)
      ).toContainText('1/1')
    })

    await test.step('Assert: after a reload the report still cites its source', async () => {
      await page.reload()
      const reply = chat.conversationBubbles().nth(1)
      await expect(reply.locator(selectors.research.turn)).toHaveAttribute(
        'data-status',
        'complete'
      )
      await expect(reply.locator(selectors.chat.messageText)).toContainText(FINDING)
      await expect(reply.locator(selectors.chat.citation)).toHaveText('1')
    })

    await test.step('Act + Assert: the report downloads as a web page with its source', async () => {
      const reply = chat.conversationBubbles().nth(1)
      await reply.locator(selectors.research.download).click()
      const saved = page.waitForEvent('download')
      await reply.locator(selectors.research.downloadFormat('html')).click()
      const download = await saved
      expect(download.suggestedFilename()).toBe('latest-news-eu-artificial-intelligence-act.html')
      const exported = await readFile(await download.path(), 'utf8')
      expect(exported).toContain(FINDING)
      expect(exported).toContain(SOURCE_URL)
    })
  })
})

/**
 * Research is switched for the whole installation here, which the suite
 * otherwise avoids (docs/E2E_TESTING.md, "Tests that change
 * installation-wide state"). No other spec reads research state, and the
 * report test above shares this file, so one worker runs the two one after
 * the other; keep them in one file. The switch is off for a few seconds only
 * and is turned on again in the test and, should the test fail in between,
 * in afterEach.
 *
 * The member's chat runs on the research model, so with research on the
 * research question would become a research turn.
 */
test.describe('@ci @research Research switched off is gone', () => {
  let switchedOff = false
  let model: ResearchModel | undefined

  test.beforeEach(async ({ page, request }) => {
    await page.addInitScript(() => localStorage.setItem('language', 'en'))
    model = await bindResearchModel(request)
  })

  test.afterEach(async ({ request }) => {
    if (switchedOff) await setResearchEnabled(true)
    switchedOff = false
    if (model) await unbindResearchModel(request, model)
    model = undefined
  })

  test('the admin turns research off: no Look deeper, and a research question gets a plain answer; turned on again, Look deeper is back', async ({
    page,
    browser,
  }) => {
    const chat = new ChatHelper(page)
    const adminContext = await browser.newContext()
    const admin = await adminContext.newPage()

    try {
      await test.step('Arrange: the member has a short answer that offers Look deeper', async () => {
        await openApp(page)
        await chat.startNewChat()
        const previousCount = await chat.sendMessage(LOOKUP)
        await chat.waitForAnswer(previousCount)
        await expect(page.locator(selectors.research.lookDeeper)).toBeVisible()
      })

      await test.step('Act: the admin switches research off', async () => {
        await login(admin, CREDENTIALS.getAdminCredentials())
        await admin.goto('/admin/setup?tab=research')
        const toggle = admin.locator(selectors.research.adminEnabled)
        await expect(toggle).toHaveAttribute('aria-checked', 'true', {
          timeout: TIMEOUTS.STANDARD,
        })
        switchedOff = true
        await toggle.click()
        await expect(toggle).toHaveAttribute('aria-checked', 'false')
      })

      await test.step('Assert: after a reload the short answer offers no Look deeper', async () => {
        const capabilities = page.waitForResponse((res) =>
          new URL(res.url()).pathname.endsWith(CAPABILITIES_PATH)
        )
        await page.reload()
        expect((await capabilities).status()).toBe(404)
        await expect(
          chat.conversationBubbles().first().locator(selectors.chat.messageDone)
        ).toBeVisible()
        await expect(page.locator(selectors.research.lookDeeper)).toHaveCount(0)
      })

      await test.step('Assert: a research question gets a plain answer without research steps', async () => {
        const previousCount = await chat.sendMessage(RESEARCH)
        await chat.waitForAnswer(previousCount)
        await expect(page.locator(selectors.research.turn)).toHaveCount(0)
        await expect(page.locator(selectors.research.lookDeeper)).toHaveCount(0)
      })

      await test.step('Undo: the admin turns research on and Look deeper is back', async () => {
        const toggle = admin.locator(selectors.research.adminEnabled)
        await toggle.click()
        await expect(toggle).toHaveAttribute('aria-checked', 'true')
        switchedOff = false
        const capabilities = page.waitForResponse((res) =>
          new URL(res.url()).pathname.endsWith(CAPABILITIES_PATH)
        )
        await page.reload()
        expect((await capabilities).status()).toBe(200)
        await expect(
          chat.conversationBubbles().first().locator(selectors.research.lookDeeper)
        ).toBeVisible()
      })
    } finally {
      await adminContext.close()
    }
  })
})

test.describe('@ci @research Research model fine-tuning', () => {
  test('fine-tuning under /ai/models is collapsed by default and offers reading and fact-checking overrides', async ({
    page,
  }) => {
    await page.addInitScript(() => localStorage.setItem('language', 'en'))
    await openApp(page)
    await page.goto('/ai/models')

    const section = page.locator(selectors.models.plannerSection)
    await expect(section).toBeVisible()
    const toggle = section.locator(selectors.models.agentModelsToggle)
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    // The account is shared with other specs, which may leave a model chosen; the badge names either state.
    await expect(section.locator(selectors.models.agentModelsSummary)).toHaveText(
      /All automatic|\d+ custom/
    )

    await toggle.click()
    await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await expect(section.locator(selectors.models.plannerSelect)).toBeVisible()
    await expect(section.locator(selectors.models.researchReadingSelect)).toBeVisible()
    await expect(section.locator(selectors.models.researchCheckingSelect)).toBeVisible()
    await expect(section.locator(selectors.models.researchLeadNote)).toContainText(
      'always use the model selected in your chat'
    )

    // The slots open the same model menu as the default models above, without saving anything.
    const reading = section.locator(selectors.models.researchReadingSelect)
    await reading.click()
    await expect(reading).toHaveAttribute('aria-expanded', 'true')
    await expect(section.locator(selectors.models.researchReadingAuto)).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(section.locator(selectors.models.researchReadingMenu)).toHaveCount(0)
    await expect(reading).toBeFocused()
  })
})
