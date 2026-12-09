import { test, expect } from '../test-setup'
import { getAuthHeaders } from '../helpers/auth'
import { INTERVALS, TIMEOUTS, getApiUrl } from '../config/config'

/**
 * J-UP-6 (UX polish plan, D13): a widget's knowledge sits in the Library under
 * the widget's name. Its folder key (TASKPROMPT:{topic}) shows nowhere: not on
 * the folder tile, the file's folder link, or the open folder's heading.
 */
test.describe('@ci Knowledge folder names', () => {
  test("J-UP-6: a widget's knowledge is found in the Library under the widget's name", async ({
    page,
    request,
    credentials,
  }) => {
    const tag = Date.now().toString(36)
    const topic = `e2e-folder-${tag}`
    const groupKey = `TASKPROMPT:${topic}`
    const widgetName = `Front desk ${tag}`
    const headers = await getAuthHeaders(request, credentials)
    let promptId: number | null = null
    let widgetId: string | null = null

    try {
      await test.step('Arrange: a widget with a topic of its own and one file in it', async () => {
        const prompt = await request.post(`${getApiUrl()}/api/v1/prompts`, {
          headers,
          data: {
            topic,
            shortDescription: `Questions at the front desk ${tag}`,
            prompt: 'Answer briefly.',
            language: 'en',
          },
        })
        expect(prompt.ok(), await prompt.text()).toBe(true)
        promptId = ((await prompt.json()) as { prompt?: { id?: number } }).prompt?.id ?? null

        const widget = await request.post(`${getApiUrl()}/api/v1/widgets`, {
          headers,
          data: { name: widgetName, websiteUrl: 'https://example.com', taskPromptTopic: topic },
        })
        expect(widget.status(), await widget.text()).toBe(201)
        widgetId = ((await widget.json()) as { widget: { widgetId: string } }).widget.widgetId

        const upload = await request.post(`${getApiUrl()}/api/v1/files/upload`, {
          headers,
          multipart: {
            'files[]': {
              name: `opening-hours-${tag}.txt`,
              mimeType: 'text/plain',
              buffer: Buffer.from(`The front desk ${tag} opens at nine.\n`),
            },
            group_key: groupKey,
            process_level: 'vectorize',
          },
        })
        expect(upload.ok(), await upload.text()).toBe(true)
      })

      await page.goto('/files')
      const tile = page.getByTestId('section-folder-grid').getByText(widgetName, { exact: true })

      await test.step('Assert: the folder tile and the file carry the widget name', async () => {
        await expect(tile).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(
          page.getByTestId('btn-file-folder').filter({ hasText: widgetName, visible: true })
        ).toHaveCount(1)
        await expect(page.locator('main')).not.toContainText('TASKPROMPT:', { useInnerText: true })
      })

      await test.step('Act and assert: the open folder is headed with the widget name', async () => {
        await tile.click()
        await expect(
          page.getByTestId('section-files-list').getByRole('heading', { name: widgetName })
        ).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(
          page.getByText(`opening-hours-${tag}.txt`).filter({ visible: true })
        ).toHaveCount(1)
        await expect(page.locator('main')).not.toContainText('TASKPROMPT:', { useInnerText: true })
      })
    } finally {
      await request.delete(
        `${getApiUrl()}/api/v1/files/groups?group_key=${encodeURIComponent(groupKey)}`,
        { headers }
      )
      if (widgetId) await request.delete(`${getApiUrl()}/api/v1/widgets/${widgetId}`, { headers })
      if (promptId) await request.delete(`${getApiUrl()}/api/v1/prompts/${promptId}`, { headers })
    }
  })

  test("another topic's knowledge tab names the folder a file is linked to", async ({
    page,
    request,
    credentials,
  }) => {
    const tag = Date.now().toString(36)
    const widgetTopic = `e2e-linked-${tag}`
    const otherTopic = `e2e-other-${tag}`
    const groupKey = `TASKPROMPT:${widgetTopic}`
    const widgetName = `Help corner ${tag}`
    const fileName = `returns-${tag}.txt`
    const headers = await getAuthHeaders(request, credentials)
    const promptIds: number[] = []
    let widgetId: string | null = null

    try {
      await test.step('Arrange: a widget file with passages and a second topic', async () => {
        for (const [topic, shortDescription] of [
          [widgetTopic, `Help corner answers ${tag}`],
          [otherTopic, `Returns desk ${tag}`],
        ]) {
          const prompt = await request.post(`${getApiUrl()}/api/v1/prompts`, {
            headers,
            data: { topic, shortDescription, prompt: 'Answer briefly.', language: 'en' },
          })
          expect(prompt.ok(), await prompt.text()).toBe(true)
          const id = ((await prompt.json()) as { prompt?: { id?: number } }).prompt?.id
          if (id) promptIds.push(id)
        }
        const widget = await request.post(`${getApiUrl()}/api/v1/widgets`, {
          headers,
          data: {
            name: widgetName,
            websiteUrl: 'https://example.com',
            taskPromptTopic: widgetTopic,
          },
        })
        expect(widget.status(), await widget.text()).toBe(201)
        widgetId = ((await widget.json()) as { widget: { widgetId: string } }).widget.widgetId
        const upload = await request.post(`${getApiUrl()}/api/v1/files/upload`, {
          headers,
          multipart: {
            'files[]': {
              name: fileName,
              mimeType: 'text/plain',
              buffer: Buffer.from(`Returns ${tag} are accepted for thirty days.\n`),
            },
            group_key: groupKey,
            process_level: 'vectorize',
          },
        })
        expect(upload.ok(), await upload.text()).toBe(true)
        await expect
          .poll(
            async () => {
              const list = await request.get(
                `${getApiUrl()}/api/v1/files?group_key=${encodeURIComponent(groupKey)}`,
                { headers }
              )
              const body = (await list.json()) as { files?: Array<{ chunks?: number }> }
              return body.files?.[0]?.chunks ?? 0
            },
            { timeout: TIMEOUTS.EXTREME, intervals: INTERVALS.STANDARD() }
          )
          .toBeGreaterThan(0)
      })

      await test.step('Act: open the second topic and its knowledge', async () => {
        await page.goto('/ai/models?tab=topics')
        await page.getByTestId(`card-prompt-${otherTopic}`).click()
        await page.getByTestId('tab-knowledge').click()
      })

      await test.step('Assert: the file is linked to the widget, by name, in passages', async () => {
        const row = page
          .getByTestId('section-available-files')
          .getByTestId('item-available-file')
          .filter({ hasText: fileName })
        await expect(row).toContainText(`Linked to: ${widgetName}`, {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(row).toContainText(/\D1 passage\b/)
        await expect(page.getByTestId('section-prompt-header').locator('h3')).toHaveText(
          `Returns desk ${tag}`
        )
        await expect(page.locator('main')).not.toContainText('TASKPROMPT:', { useInnerText: true })
      })
    } finally {
      await request.delete(
        `${getApiUrl()}/api/v1/files/groups?group_key=${encodeURIComponent(groupKey)}`,
        { headers }
      )
      if (widgetId) await request.delete(`${getApiUrl()}/api/v1/widgets/${widgetId}`, { headers })
      for (const id of promptIds) {
        await request.delete(`${getApiUrl()}/api/v1/prompts/${id}`, { headers })
      }
    }
  })
})
