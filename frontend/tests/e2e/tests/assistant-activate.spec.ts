import { test, expect } from '../test-setup'
import { getAuthHeaders } from '../helpers/auth'
import { isAgentsEnabled } from '../helpers/features'
import { getApiUrl, TIMEOUTS } from '../config/config'

test.describe('@ci Agents activate', () => {
  test('one press makes an agent run, and the next one applies a change', async ({
    page,
    request,
    credentials,
  }) => {
    test.skip(!(await isAgentsEnabled(request, credentials)), 'AGENTS.ENABLED is off')

    const headers = await getAuthHeaders(request, credentials)
    const agentsUrl = `${getApiUrl()}/api/v1/agents`
    const created = await request.post(agentsUrl, {
      headers,
      data: { name: `Activate ${Date.now()}`, description: 'Collects the news' },
    })
    expect(created.ok()).toBeTruthy()
    const agent = ((await created.json()) as { agent: { id: number; draft: AgentDraft } }).agent
    const url = `${agentsUrl}/${agent.id}`

    try {
      const triggers = await request.get(`${url}/triggers`, { headers })
      const { savedTasksEnabled } = (await triggers.json()) as { savedTasksEnabled: boolean }
      if (savedTasksEnabled) {
        const draft = agent.draft
        draft.triggers.schedules = [
          {
            id: 'sch-news',
            name: 'Collect the news of today',
            enabled: true,
            allowUnattended: false,
            every: { unit: 'day', at: '07:00' },
            tz: 'Europe/Berlin',
            instruction: 'Collect the news of today',
            delivery: 'email',
          },
        ]
        const saved = await request.patch(url, { headers, data: { draft } })
        expect(saved.ok()).toBeTruthy()
      }

      await page.goto(`/ai/agents/${agent.id}`)
      const card = page.getByTestId('section-builder-activate')
      const status = page.getByTestId('badge-assistant-status')
      const activate = page.getByTestId('btn-activate-assistant')
      await expect(status).toHaveText('Not active', { timeout: TIMEOUTS.STANDARD })
      // What it takes to start is on the page, the rest is folded away.
      await expect(page.getByTestId('section-builder-instructions')).toBeVisible()
      await expect(page.getByTestId('section-builder-models')).toBeHidden()

      await activate.click()
      await expect(status).toHaveText('Active', { timeout: TIMEOUTS.STANDARD })
      await expect(activate).toBeHidden()
      if (savedTasksEnabled) {
        await expect(card).toContainText('Every day at 07:00. You get the result by email.')
        await expect(page.getByTestId('text-next-run-sch-news')).toContainText('Next run:')
      }

      await page.getByTestId('details-basics-advanced').locator('> summary').click()
      await page.getByTestId('input-assistant-greeting').fill('Hi, I collect the news.')
      await expect(activate).toHaveText('Apply changes', { timeout: TIMEOUTS.STANDARD })
      await activate.click()
      await expect(activate).toBeHidden({ timeout: TIMEOUTS.STANDARD })
      await expect(status).toHaveText('Active')
    } finally {
      await request.patch(url, { headers, data: { status: 'archived' } })
      await request.delete(url, { headers })
    }
  })
})

type AgentDraft = { triggers: { schedules: Record<string, unknown>[] } }
