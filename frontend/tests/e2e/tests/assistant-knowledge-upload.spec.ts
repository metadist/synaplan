import { test, expect } from '../test-setup'
import { isAgentsEnabled } from '../helpers/features'
import { TIMEOUTS } from '../config/config'

test.describe('@ci Agents knowledge upload', () => {
  test('Add a file does not scroll the app shell', async ({ page, request, credentials }) => {
    test.skip(
      !(await isAgentsEnabled(request, credentials)),
      'Assistants are off; the builder is not reachable'
    )

    // This spec does not need the chat composer (openApp would wait for it).
    await page.goto('/ai/agents')
    await expect(page.locator('[data-testid="view-assistants"]')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })

    await page.getByTestId('btn-create-assistant-header').click()
    await expect(page.getByTestId('section-template-gallery')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await page.getByTestId('card-template-empty').click()
    await page.getByTestId('input-start-task').fill('Answer from the files I add')
    await page.getByTestId('btn-start-create').click()
    await expect(page).toHaveURL(/\/ai\/agents\/\d+/, { timeout: TIMEOUTS.STANDARD })
    await page.getByTestId('details-builder-more').locator('> summary').click()
    await expect(page.getByTestId('section-builder-knowledge')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })

    const knowledge = page.getByTestId('section-builder-knowledge')
    await knowledge.scrollIntoViewIfNeeded()

    // AssistantsView fallthrough overwrites MainLayout's root testid, so the
    // overflow-y-auto <main> is the shell that used to jump on sr-only focus.
    const shell = page.getByTestId('section-primary-content')
    await expect(shell).toBeVisible()
    const before = await shell.evaluate((el) => el.scrollTop)

    const chooserPromise = page.waitForEvent('filechooser')
    await page.getByTestId('btn-knowledge-file').click()
    const chooser = await chooserPromise
    await chooser.setFiles([])

    const after = await shell.evaluate((el) => el.scrollTop)
    expect(after).toBe(before)
  })
})
