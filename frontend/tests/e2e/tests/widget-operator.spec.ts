import type { Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import {
  createWidgetViaApi,
  deleteWidgetViaApi,
  openWidgetOnTestPage,
  countWidgetMessages,
  waitForWidgetAnswer,
  getApiUrl,
} from '../helpers/widget'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS, URLS } from '../config/config'
import { PROMPTS, WIDGET_NAMES } from '../config/test-data'

/**
 * The toast follows the request's own update, so the view has settled once
 * it shows. An error toast fails the step at once.
 */
async function waitForSwitchToast(page: Page): Promise<void> {
  const error = page.locator(selectors.notification.error)
  await expect(page.locator(selectors.notification.success).or(error)).toBeVisible()
  await expect(error).toHaveCount(0)
}

/**
 * A takeover or handback reaches the operator view twice: as the answer to
 * the operator's request and as the realtime event the backend publishes
 * before it answers. Each switch must show one system notice and count the
 * session once. The CI stack has no Centrifugo, so there this walks the
 * request path; a dev stack with realtime also gets the event first. Both
 * orders are pinned in Vitest (useWidgetSessionModes.spec.ts and
 * WidgetSessionsView.takeover.spec.ts).
 */
test.describe('@ci Widget operator view', () => {
  let widgetId: string | null = null

  test.afterEach(async ({ request, credentials }) => {
    if (widgetId) await deleteWidgetViaApi(request, credentials, widgetId)
    widgetId = null
  })

  test('take over and hand back count the session once', async ({ page, request, credentials }) => {
    const widget = await createWidgetViaApi(
      request,
      credentials,
      WIDGET_NAMES.unique('Widget Operator Takeover'),
      { websiteUrl: URLS.TEST_PAGE_URL }
    )
    widgetId = widget.widgetId
    const view = selectors.widgets.sessions

    await test.step('Arrange: a visitor chat with one answer', async () => {
      await openWidgetOnTestPage(page, widget.widgetId, getApiUrl())
      const widgetHost = page.locator(selectors.widget.host)
      const previousCount = await countWidgetMessages(page)
      await widgetHost.locator(selectors.widget.input).fill(PROMPTS.SMOKE_TEST)
      await widgetHost.locator(selectors.widget.sendButton).click()
      await waitForWidgetAnswer(page, previousCount)
    })

    await test.step('Arrange: the operator opens that chat', async () => {
      await page.goto(`/channels/widgets/${widget.widgetId}/chats`)
      await expect(page.locator(view.page)).toBeVisible()
      await page.locator(view.item).click()
      await expect(page.locator(view.userMessage)).toBeVisible()
      await expect(page.locator(view.statTotal)).toHaveAttribute('data-count', '1')
      await expect(page.locator(view.statAi)).toHaveAttribute('data-count', '1')
    })

    await test.step('Act: take over', async () => {
      await page.locator(view.takeOverButton).click()
      await page.locator(selectors.dialog.confirmBtn).click()
      await waitForSwitchToast(page)
    })

    await test.step('Assert: one notice, one human session', async () => {
      await expect(page.locator(view.systemMessage)).toHaveCount(1)
      await expect(page.locator(view.statTotal)).toHaveAttribute('data-count', '1')
      await expect(page.locator(view.statHuman)).toHaveAttribute('data-count', '1')
      await expect(page.locator(view.statAi)).toHaveAttribute('data-count', '0')
    })

    await test.step('Act: hand back', async () => {
      // The takeover toast closes itself after 5 s; the next one must be new.
      await expect(page.locator(selectors.notification.success)).toBeHidden({
        timeout: TIMEOUTS.STANDARD,
      })
      await page.locator(view.handBackButton).click()
      await page.locator(selectors.dialog.confirmBtn).click()
      await waitForSwitchToast(page)
    })

    await test.step('Assert: one more notice, one AI session', async () => {
      await expect(page.locator(view.systemMessage)).toHaveCount(2)
      await expect(page.locator(view.statTotal)).toHaveAttribute('data-count', '1')
      await expect(page.locator(view.statAi)).toHaveAttribute('data-count', '1')
      await expect(page.locator(view.statHuman)).toHaveAttribute('data-count', '0')
    })

    await test.step('Assert: a reload shows the same', async () => {
      await page.reload()
      await page.locator(view.item).click()
      await expect(page.locator(view.userMessage)).toBeVisible()
      await expect(page.locator(view.systemMessage)).toHaveCount(2)
      await expect(page.locator(view.statTotal)).toHaveAttribute('data-count', '1')
      await expect(page.locator(view.statAi)).toHaveAttribute('data-count', '1')
    })
  })
})
