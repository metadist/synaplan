import { test, expect } from '../test-setup'
import { getAuthHeaders } from '../helpers/auth'
import { isAgentsEnabled } from '../helpers/features'
import { getApiUrl, TIMEOUTS } from '../config/config'

test.describe('@ci Agents from a sentence', () => {
  test('one sentence becomes an agent that is tried, changed and activated', async ({
    page,
    request,
    credentials,
  }) => {
    test.skip(!(await isAgentsEnabled(request, credentials)), 'AGENTS.ENABLED is off')

    let url = ''
    try {
      await page.goto('/ai/agents')
      await page.getByTestId('btn-create-assistant-header').click()
      const field = page.getByTestId('input-describe-agent')
      await field.fill('Every morning at 7, mail me the open-source news')
      await field.press('Enter')

      await expect(page).toHaveURL(/\/ai\/agents\/\d+$/, { timeout: TIMEOUTS.LONG })
      const id = page.url().split('/').pop()
      url = `${getApiUrl()}/api/v1/agents/${id}`
      const notice = page.getByTestId('notice-described-agent')
      await expect(notice).toBeVisible({ timeout: TIMEOUTS.STANDARD })

      const headers = await getAuthHeaders(request, credentials)
      const triggers = await request.get(`${url}/triggers`, { headers })
      const { savedTasksEnabled } = (await triggers.json()) as { savedTasksEnabled: boolean }
      const card = page.getByTestId('section-builder-activate')
      if (savedTasksEnabled) {
        await expect(card).toContainText('Every day at 07:00. You get the result by email.')

        await page.locator('[data-testid^="btn-edit-trigger-sch-"]').click()
        await page.getByTestId('input-schedule-at').fill('06:30')
        await page.getByTestId('btn-save-schedule').click()
        await expect(card).toContainText('Every day at 06:30. You get the result by email.')
      } else {
        await expect(page.getByTestId('text-open-point-no_schedules')).toBeVisible()
      }

      // The task of a schedule is what it is tried with. Without one the cursor waits in the field.
      await page.getByTestId('btn-try-assistant').click()
      if (!savedTasksEnabled) {
        await expect(page.getByTestId('input-test-message')).toBeFocused()
        await page.keyboard.type('What is new today?')
        await page.keyboard.press('Enter')
      }
      const question = 1
      await expect(page.getByTestId('list-test-messages').locator('p')).toHaveCount(question + 1, {
        timeout: TIMEOUTS.VERY_LONG,
      })

      await page.getByTestId('btn-activate-assistant').click()
      await expect(page.getByTestId('badge-assistant-status')).toHaveText('Active', {
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(notice).toBeHidden()
      if (savedTasksEnabled) await expect(card).toContainText('Next run:')
    } finally {
      if (url) {
        const headers = await getAuthHeaders(request, credentials)
        await request.patch(url, { headers, data: { status: 'archived' } })
        await request.delete(url, { headers })
      }
    }
  })

  test('the short form makes one without a word from a model', async ({
    page,
    request,
    credentials,
  }) => {
    test.skip(!(await isAgentsEnabled(request, credentials)), 'AGENTS.ENABLED is off')

    let url = ''
    try {
      await page.goto('/ai/agents/new')
      await page.getByTestId('card-template-empty').click()
      await page.getByTestId('input-start-task').fill('Collect the news of the last 24 hours')
      await expect(page.getByTestId('input-start-name')).toHaveValue(
        'Collect the news of the last 24 hours'
      )
      const schedule = page.getByTestId('btn-place-schedule')
      const works = await schedule.isVisible()
      if (works) {
        await schedule.click()
        await page.getByTestId('input-schedule-at').fill('07:00')
      }
      await page.getByTestId('btn-start-create').click()

      await expect(page).toHaveURL(/\/ai\/agents\/\d+$/, { timeout: TIMEOUTS.STANDARD })
      url = `${getApiUrl()}/api/v1/agents/${page.url().split('/').pop()}`
      const card = page.getByTestId('section-builder-activate')
      await expect(card).toContainText(
        works
          ? 'Every day at 07:00. You get the result by email.'
          : 'Answers when you chat with it.'
      )
      await page.getByTestId('btn-activate-assistant').click()
      await expect(page.getByTestId('badge-assistant-status')).toHaveText('Active', {
        timeout: TIMEOUTS.STANDARD,
      })
    } finally {
      if (url) {
        const headers = await getAuthHeaders(request, credentials)
        await request.patch(url, { headers, data: { status: 'archived' } })
        await request.delete(url, { headers })
      }
    }
  })
})
