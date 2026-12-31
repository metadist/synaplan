import type { Page, APIRequestContext } from '@playwright/test'
import { expect } from '@playwright/test'
import { TIMEOUTS, INTERVALS, getApiUrl } from '../config/config'
import { WIDGET_DEFAULTS, WIDGET_TEST_URLS } from '../config/test-data'
import { getAuthHeaders } from './auth'
import { selectors } from './selectors'
import { createServer } from 'node:http'
import type { AddressInfo } from 'node:net'
import path from 'path'
import { readFileSync } from 'fs'
import { fileURLToPath } from 'url'

export { getApiUrl }

/**
 * Create a widget via the REST API (setup shortcut — the UI creation modal
 * is covered by the "applies settings and auto-open" spec). Returns the
 * public widgetId used by the embed script.
 */
export async function createWidgetViaApi(
  request: APIRequestContext,
  credentials: { user: string; pass: string },
  name: string,
  options: { websiteUrl?: string; config?: Record<string, unknown> } = {}
): Promise<{ widgetId: string; name: string }> {
  const headers = await getAuthHeaders(request, credentials)
  const response = await request.post(`${getApiUrl()}/api/v1/widgets`, {
    headers,
    data: {
      name,
      websiteUrl: options.websiteUrl ?? WIDGET_TEST_URLS.EXAMPLE_DOMAIN,
      ...(options.config ? { config: options.config } : {}),
    },
  })
  if (response.status() !== 201) {
    const body = await response.text()
    throw new Error(`Widget API create failed: ${response.status()} ${body}`)
  }
  const json = await response.json()
  return { widgetId: json.widget.widgetId as string, name }
}

/**
 * Patch widget config/status via the REST API. The backend merges the given
 * config keys into the existing config (array_replace), so partial patches
 * are safe.
 */
export async function updateWidgetViaApi(
  request: APIRequestContext,
  credentials: { user: string; pass: string },
  widgetId: string,
  patch: { config?: Record<string, unknown>; status?: 'active' | 'inactive' }
): Promise<void> {
  const headers = await getAuthHeaders(request, credentials)
  const response = await request.put(`${getApiUrl()}/api/v1/widgets/${widgetId}`, {
    headers,
    data: patch,
  })
  if (!response.ok()) {
    const body = await response.text()
    throw new Error(`Widget API update failed: ${response.status()} ${body}`)
  }
}

export async function deleteWidgetViaApi(
  request: APIRequestContext,
  credentials: { user: string; pass: string },
  widgetId: string
): Promise<void> {
  const headers = await getAuthHeaders(request, credentials)
  const response = await request.delete(`${getApiUrl()}/api/v1/widgets/${widgetId}`, { headers })
  if (response.status() !== 404 && !response.ok()) {
    const body = await response.text()
    throw new Error(`Widget API delete failed: ${response.status()} ${body}`)
  }
}

const widgetTestHtml = readFileSync(
  path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../fixtures/widget-test.html'),
  'utf-8'
)

/** Go to widget-test.html with widgetId and apiUrl in query; works on dev (5173→8000) and test stack (8001). */
export async function gotoWidgetTestPage(
  page: Page,
  widgetId: string,
  apiUrl: string,
  extra: Record<string, string> = {}
): Promise<void> {
  await page.route(/\/widget-test\.html/, async (route) => {
    await route.fulfill({ contentType: 'text/html', body: widgetTestHtml })
  })

  const params = new URLSearchParams({ widgetId, apiUrl, ...extra })
  const url = `/widget-test.html?${params.toString()}`
  await page.goto(url, { waitUntil: 'domcontentloaded' })

  const loadError = page.locator(selectors.widget.loadError)
  if (await loadError.isVisible()) {
    const msg = await loadError.textContent()
    throw new Error(`Widget script failed to load. Page error: ${msg?.trim() ?? 'unknown'}`)
  }
}

/**
 * Serves the widget test page from a server of its own, as a customer's site
 * does. Open it in a context without `page.route`: with a route installed,
 * Playwright answers every CORS preflight itself.
 */
export async function startCustomerSite(): Promise<{
  host: string
  widgetPageUrl: (widgetId: string, apiUrl: string) => string
  close: () => Promise<void>
}> {
  const server = createServer((_req, res) => {
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' })
    res.end(widgetTestHtml)
  })
  await new Promise<void>((listening) => server.listen(0, '127.0.0.1', listening))
  const host = `127.0.0.1:${(server.address() as AddressInfo).port}`
  return {
    host,
    widgetPageUrl: (widgetId, apiUrl) =>
      `http://${host}/?${new URLSearchParams({ widgetId, apiUrl }).toString()}`,
    close: () =>
      new Promise<void>((closed) => {
        server.close(() => closed())
        server.closeAllConnections()
      }),
  }
}

/** Open widget on test page: goto, click button, wait for chat window (Shadow DOM). */
export async function openWidgetOnTestPage(
  page: Page,
  widgetId: string,
  apiUrl: string,
  extra: Record<string, string> = {}
): Promise<void> {
  await gotoWidgetTestPage(page, widgetId, apiUrl, extra)
  await openWidgetChat(page)
}

/** On a page that embeds the widget: click its button and wait for the chat window. */
export async function openWidgetChat(page: Page): Promise<void> {
  const widgetButton = page.locator(selectors.widget.button)
  try {
    await widgetButton.waitFor({ state: 'visible', timeout: TIMEOUTS.LONG })
  } catch {
    const loadError = page.locator(selectors.widget.loadError)
    if ((await loadError.count()) > 0) {
      const msg = await loadError.textContent()
      throw new Error(`Widget did not load. Page error: ${msg?.trim() ?? 'unknown'}`)
    }
    throw new Error('Widget button never became visible and no widget-load-error was shown')
  }
  await widgetButton.click()

  const widgetHost = page.locator(selectors.widget.host)
  await widgetHost.waitFor({ state: 'attached', timeout: TIMEOUTS.LONG })
  const chatWindow = widgetHost.locator(selectors.widget.chatWindow)
  await chatWindow.waitFor({ state: 'visible', timeout: TIMEOUTS.LONG })
}

export async function countWidgetMessages(page: Page): Promise<number> {
  const widgetHost = page.locator(selectors.widget.host)
  const messagesContainer = widgetHost.locator(selectors.widget.messagesContainer)
  await messagesContainer.waitFor({ state: 'attached', timeout: TIMEOUTS.STANDARD })
  return messagesContainer.locator(selectors.widget.messageContainers).count()
}

export async function waitForWidgetAnswer(page: Page, previousCount: number): Promise<string> {
  await expect
    .poll(
      async () => {
        const currentCount = await countWidgetMessages(page)
        return currentCount > previousCount ? currentCount : null
      },
      { timeout: TIMEOUTS.VERY_LONG, intervals: INTERVALS.FAST() }
    )
    .not.toBeNull()

  const widgetHost = page.locator(selectors.widget.host)
  await widgetHost
    .locator(selectors.widget.messageDone)
    .last()
    .waitFor({ state: 'visible', timeout: TIMEOUTS.VERY_LONG })

  const aiTextElement = widgetHost.locator(selectors.widget.messageAiText).last()
  return (await aiTextElement.innerText()).trim().toLowerCase()
}

export async function createTestWidget(
  page: Page,
  name: string,
  websiteUrl: string = WIDGET_TEST_URLS.EXAMPLE_DOMAIN
): Promise<{ widgetId: string; name: string }> {
  await page.goto('/channels/widgets')
  await page.waitForSelector(selectors.widgets.page, { timeout: TIMEOUTS.LONG })
  await page.click(selectors.widgets.createButton)
  await page.waitForSelector(selectors.widgets.wizard.modal, { timeout: TIMEOUTS.SHORT })

  // Step 1: name & website; steps 2-4 (appearance, data sources, options)
  // have valid defaults, so skip through them and create.
  await page.fill(selectors.widgets.wizard.nameInput, name)
  await page.fill(selectors.widgets.wizard.websiteInput, websiteUrl)
  for (let step = 0; step < 3; step++) {
    await page.click(selectors.widgets.wizard.nextButton)
  }
  await page.click(selectors.widgets.wizard.createButton)

  await page.waitForSelector(selectors.widgets.successModal.modal, { timeout: TIMEOUTS.STANDARD })

  const embedCodeElement = page.locator(selectors.widgets.successModal.modal).locator('pre code')
  await expect
    .poll(
      async () => {
        const text = await embedCodeElement.textContent()
        return text && text.includes('widgetId') && text.trim().length > 0 ? text : null
      },
      { timeout: TIMEOUTS.STANDARD, intervals: INTERVALS.FAST() }
    )
    .not.toBeNull()

  const embedCode = await embedCodeElement.textContent()
  const widgetIdMatch = embedCode?.match(/["']?widgetId["']?\s*:\s*["']([^"']+)["']/)
  if (!widgetIdMatch?.[1]) {
    throw new Error('Could not extract widgetId from embed code')
  }

  const closeButton = page
    .locator(selectors.widgets.successModal.modal)
    .locator(selectors.widgets.successModal.closeButton)
    .last()
  await closeButton.scrollIntoViewIfNeeded()
  await closeButton.click()
  await page.waitForSelector(selectors.widgets.successModal.modal, {
    state: 'hidden',
    timeout: TIMEOUTS.SHORT,
  })

  return { widgetId: widgetIdMatch[1], name }
}

export async function updateWidgetSettings(
  page: Page,
  widgetName: string,
  settings: {
    autoMessage?: string
    autoOpen?: boolean
    allowFileUpload?: boolean
    isActive?: boolean
    messageLimit?: number
    maxFileSize?: number
    fileUploadLimit?: number
  }
): Promise<void> {
  const finalSettings = {
    autoOpen: settings.autoOpen ?? WIDGET_DEFAULTS.AUTO_OPEN,
    allowFileUpload: settings.allowFileUpload ?? WIDGET_DEFAULTS.ALLOW_FILE_UPLOAD,
    isActive: settings.isActive ?? WIDGET_DEFAULTS.IS_ACTIVE,
    autoMessage: settings.autoMessage ?? WIDGET_DEFAULTS.AUTO_MESSAGE,
    messageLimit: settings.messageLimit ?? WIDGET_DEFAULTS.MESSAGE_LIMIT,
    maxFileSize: settings.maxFileSize ?? WIDGET_DEFAULTS.MAX_FILE_SIZE,
    fileUploadLimit: settings.fileUploadLimit ?? WIDGET_DEFAULTS.FILE_UPLOAD_LIMIT,
  }

  // Find widget by name – clicking the advanced button now navigates to the detail page
  const widgetCard = page
    .locator(selectors.widgets.widgetCard.item)
    .filter({ hasText: widgetName })
    .first()
  await widgetCard.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })

  await widgetCard.locator(selectors.widgets.widgetCard.advancedButton).click()
  await page
    .locator(selectors.widgets.detailPage.settingsButton)
    .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
  await page.locator(selectors.widgets.detailPage.settingsButton).click()
  await page.waitForSelector(selectors.widgets.advancedConfig.modal, { timeout: TIMEOUTS.STANDARD })

  const behaviorSection = page.locator(selectors.widgets.advancedConfig.behaviorTab)
  const isBehaviorTabVisible = await behaviorSection.isVisible()
  if (!isBehaviorTabVisible) {
    await page.locator(selectors.widgets.advancedConfig.tabGroupSetup).click()
    await page.locator(selectors.widgets.advancedConfig.tabButtonBehavior).click()
    await behaviorSection.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
  }

  await page
    .locator(selectors.widgets.advancedConfig.autoMessageInput)
    .fill(finalSettings.autoMessage)
  await page
    .locator(selectors.widgets.advancedConfig.messageLimitInput)
    .fill(finalSettings.messageLimit.toString())
  // Toggle allowFileUpload – maxFileSize and fileUploadLimit are inside v-if="config.allowFileUpload"
  const fileUploadCheckbox = behaviorSection.locator(
    selectors.widgets.advancedConfig.allowFileUploadCheckbox
  )
  const fileUploadChecked = await fileUploadCheckbox.isChecked()
  if (fileUploadChecked !== finalSettings.allowFileUpload) {
    await behaviorSection.locator(selectors.widgets.advancedConfig.allowFileUploadLabel).click()
    if (finalSettings.allowFileUpload) {
      await behaviorSection
        .locator(selectors.widgets.advancedConfig.fileUploadLimitInput)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    }
  }

  if (finalSettings.allowFileUpload) {
    const fileUploadLimitInput = behaviorSection.locator(
      selectors.widgets.advancedConfig.fileUploadLimitInput
    )
    await fileUploadLimitInput.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    await fileUploadLimitInput.fill(finalSettings.fileUploadLimit.toString())
    await page
      .locator(selectors.widgets.advancedConfig.maxFileSizeInput)
      .fill(finalSettings.maxFileSize.toString())
  }

  const autoOpenLabel = behaviorSection
    .locator('label')
    .filter({ hasText: /auto.*open|automatisch.*öffnen/i })
  const autoOpenCheckbox = autoOpenLabel.locator('input[type="checkbox"]')
  const autoOpenChecked = await autoOpenCheckbox.isChecked()
  if (autoOpenChecked !== finalSettings.autoOpen) {
    await autoOpenLabel.click()
  }

  const activeLabel = behaviorSection
    .locator('label')
    .filter({ hasText: /widget.*active|widget.*aktiv/i })
    .first()
  const activeCheckbox = activeLabel.locator('input[type="checkbox"]')
  const activeChecked = await activeCheckbox.isChecked()
  if (activeChecked !== finalSettings.isActive) {
    await activeLabel.click()
  }

  await page.locator(selectors.widgets.advancedConfig.saveButton).scrollIntoViewIfNeeded()
  await page.locator(selectors.widgets.advancedConfig.saveButton).click()
  await page.waitForSelector(selectors.widgets.advancedConfig.modal, {
    state: 'hidden',
    timeout: TIMEOUTS.STANDARD,
  })
}

async function saveAdvancedConfig(page: Page): Promise<void> {
  await page.locator(selectors.widgets.advancedConfig.saveButton).scrollIntoViewIfNeeded()
  await page.locator(selectors.widgets.advancedConfig.saveButton).click()
  await page.waitForSelector(selectors.widgets.advancedConfig.modal, {
    state: 'hidden',
    timeout: TIMEOUTS.STANDARD,
  })
}

export async function setWidgetTaskPrompt(
  page: Page,
  widgetName: string,
  promptContent: string,
  selectionRules?: string,
  filePath?: string
): Promise<void> {
  const widgetCard = page
    .locator(selectors.widgets.widgetCard.item)
    .filter({ hasText: widgetName })
    .first()
  await widgetCard.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })

  await widgetCard.locator(selectors.widgets.widgetCard.advancedButton).click()
  await page
    .locator(selectors.widgets.detailPage.settingsButton)
    .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
  await page.locator(selectors.widgets.detailPage.settingsButton).click()
  await page.waitForSelector(selectors.widgets.advancedConfig.modal, { timeout: TIMEOUTS.STANDARD })

  const assistantTab = page.locator(selectors.widgets.advancedConfig.assistantTab)
  const isAssistantTabVisible = await assistantTab.isVisible()
  if (!isAssistantTabVisible) {
    await page.locator(selectors.widgets.advancedConfig.tabGroupAiSetup).click()
    await page.locator(selectors.widgets.advancedConfig.tabButtonAssistant).click()
    await assistantTab.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
  }

  const manualCreateButton = page.locator(selectors.widgets.advancedConfig.manualCreateButton)
  const isManualCreateVisible = await manualCreateButton.isVisible()

  if (isManualCreateVisible) {
    await manualCreateButton.click()
    await page
      .locator(selectors.widgets.advancedConfig.promptContentInput)
      .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
  }

  const promptContentInput = page.locator(selectors.widgets.advancedConfig.promptContentInput)
  await promptContentInput.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
  await promptContentInput.fill(promptContent)

  if (selectionRules) {
    const selectionRulesInput = page.locator(selectors.widgets.advancedConfig.selectionRulesInput)
    await selectionRulesInput.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    await selectionRulesInput.fill(selectionRules)
  }

  const needsSaveForFileUpload = isManualCreateVisible && filePath

  if (needsSaveForFileUpload) {
    await saveAdvancedConfig(page)

    await page.locator(selectors.widgets.detailPage.settingsButton).click()
    await page.waitForSelector(selectors.widgets.advancedConfig.modal, {
      timeout: TIMEOUTS.STANDARD,
    })
    const assistantTab = page.locator(selectors.widgets.advancedConfig.assistantTab)
    const isAssistantTabVisible = await assistantTab.isVisible()
    if (!isAssistantTabVisible) {
      await page.locator(selectors.widgets.advancedConfig.tabGroupAiSetup).click()
      await page.locator(selectors.widgets.advancedConfig.tabButtonAssistant).click()
      await assistantTab.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    }
  }

  if (filePath) {
    const assistantSection = page.locator(selectors.widgets.advancedConfig.assistantTab)
    const knowledgeBaseSection = assistantSection
      .locator('label')
      .filter({ hasText: /knowledge.*base|wissensbasis/i })
      .first()
    await knowledgeBaseSection.scrollIntoViewIfNeeded()

    const fileInput = assistantSection.locator('input[type="file"]').first()
    await fileInput.waitFor({ state: 'attached', timeout: TIMEOUTS.SHORT })
    await fileInput.setInputFiles(filePath)

    // Wait for file to appear in the list (implicitly waits for upload/spinner to finish)
    const fileName = path.basename(filePath)
    await assistantSection
      .locator(`text=${fileName}`)
      .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
  }

  if (!needsSaveForFileUpload || filePath) {
    await saveAdvancedConfig(page)
  }
}
