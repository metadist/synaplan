import { test, expect } from '../test-setup'
import { getAuthHeaders } from '../helpers/auth'
import { isAgentsEnabled } from '../helpers/features'
import { selectors } from '../helpers/selectors'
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
    const name = `Activate ${Date.now()}`
    const created = await request.post(agentsUrl, {
      headers,
      data: { name, description: 'Collects the news' },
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

      if (savedTasksEnabled) {
        // Its task belongs to the agent: deleted on the tasks page, the
        // schedule is off here at once, and no later change brings it back.
        const task = page.getByTestId('saved-task-card').filter({ hasText: name })
        const openTasks = async () => {
          await page.goto('/tasks')
          await expect(page.getByTestId('page-saved-tasks')).toBeVisible({
            timeout: TIMEOUTS.STANDARD,
          })
          await expect(page.getByText('Loading')).toHaveCount(0)
        }
        await openTasks()
        await expect(task).toContainText('Every day at 07:00 (Europe/Berlin)', {
          timeout: TIMEOUTS.STANDARD,
        })
        await task.getByTestId('btn-delete-saved-task').click()
        await expect(page.locator(selectors.dialog.panel)).toContainText(name)
        await page.locator(selectors.dialog.confirmBtn).click()
        await expect(task).toHaveCount(0)

        await page.goto(`/ai/agents/${agent.id}`)
        await expect(status).toHaveText('Active', { timeout: TIMEOUTS.STANDARD })
        await expect(activate).toBeHidden()
        await expect(card).not.toContainText('Every day at 07:00')
        await page.getByTestId('details-basics-advanced').locator('> summary').click()
        await page.getByTestId('input-assistant-greeting').fill('Hi again.')
        await expect(activate).toHaveText('Apply changes', { timeout: TIMEOUTS.STANDARD })
        await activate.click()
        await expect(activate).toBeHidden({ timeout: TIMEOUTS.STANDARD })
        await openTasks()
        await expect(task).toHaveCount(0)

        // Turned on again on the agent, it runs again.
        await page.goto(`/ai/agents/${agent.id}`)
        await page.getByTestId('row-schedule-sch-news').getByRole('checkbox').check()
        await expect(activate).toHaveText('Apply changes', { timeout: TIMEOUTS.STANDARD })
        await activate.click()
        await expect(activate).toBeHidden({ timeout: TIMEOUTS.STANDARD })
        await expect(card).toContainText('Every day at 07:00.')
        await expect(page.getByTestId('text-next-run-sch-news')).toContainText('Next run:')
        await openTasks()
        await expect(task).toHaveCount(1)
      }
    } finally {
      await request.patch(url, { headers, data: { status: 'archived' } })
      await request.delete(url, { headers })
    }
  })
})

type AgentDraft = { triggers: { schedules: Record<string, unknown>[] } }
