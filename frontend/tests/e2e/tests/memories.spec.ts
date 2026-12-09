import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp } from '../helpers/auth'
import { openMemories } from '../helpers/memories'
import { ChatHelper } from '../helpers/chat'
import { TIMEOUTS, INTERVALS, getApiUrl } from '../config/config'

const MEM = selectors.memories

/**
 * User memories live in Qdrant (qdrant_test service in the test stack).
 *
 * Manual CRUD uses the AI-free "advanced" form of the memory dialog, so no
 * model call is involved. Automatic extraction runs synchronously in the
 * test env (messenger.yaml `when@test` routes ExtractMemoriesCommand to the
 * sync transport) with a deterministic TestProvider contract: a chat message
 * containing `memorize: some_key = some value` yields exactly one `create`
 * action, `forget: some_key` one `delete` suggestion for that memory;
 * everything else extracts nothing.
 */
test.describe('@ci Memories', () => {
  test('user can create a memory manually and delete it', async ({ page }) => {
    const key = `e2e_key_${Date.now()}`
    const value = `E2E memory value ${Date.now()}`

    await test.step('Arrange: open the memories page', async () => {
      await openApp(page)
      await openMemories(page)
    })

    await test.step('Act: create a memory via the advanced form', async () => {
      await page.locator(MEM.btnCreate).click()
      await page.locator(MEM.formModal).waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await page.locator(MEM.btnModeAdvanced).click()
      await page.locator(MEM.inputCategory).fill('preferences')
      await page.locator(MEM.inputKey).fill(key)
      await page.locator(MEM.inputValue).fill(value)
      await page.locator(MEM.btnSave).click()
      await page.locator(MEM.formModal).waitFor({ state: 'hidden', timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: the memory appears in the list', async () => {
      await expect(
        page.locator(MEM.item).filter({ hasText: key }).filter({ visible: true })
      ).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: the memory survives a reload', async () => {
      await page.reload()
      await expect(
        page.locator(MEM.item).filter({ hasText: key }).filter({ visible: true })
      ).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Act: delete the memory with confirmation', async () => {
      const row = page.locator(MEM.item).filter({ hasText: key }).filter({ visible: true })
      await row.locator(MEM.btnDelete).click()
      const confirmBtn = page.locator(selectors.dialog.confirmBtn)
      await confirmBtn.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await confirmBtn.click()
    })

    await test.step('Assert: the memory is gone', async () => {
      await expect(
        page.locator(MEM.item).filter({ hasText: key }).filter({ visible: true })
      ).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })
    })
  })

  test('a chat turn with a memorizable fact creates a memory automatically', async ({ page }) => {
    // Cold-boot arrange plus a chat round-trip plus waiting for the extractor
    // does not fit the 60s default under shard load; without the headroom the
    // generous waits inside openApp() and waitForAnswer() cannot be reached
    // and the test dies on the wall clock, reporting no failing step.
    test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG)
    const value = `teal-${Date.now()}`
    const chat = new ChatHelper(page)

    await test.step('Arrange: open app on a fresh chat', async () => {
      await openApp(page)
      await chat.startNewChat()
    })

    await test.step('Act: state a fact the extractor should pick up', async () => {
      const previousCount = await chat.sendMessage(`Please memorize: favorite_color = ${value}`)
      const answer = await chat.waitForAnswer(previousCount)
      expect(answer.length).toBeGreaterThan(0)
    })

    await test.step('Assert: the memory shows up via the API', async () => {
      // Extraction is dispatched right after the SSE stream completes;
      // poll briefly instead of assuming strict ordering.
      await expect
        .poll(
          async () => {
            const res = await page.request.get(`${getApiUrl()}/api/v1/user/memories`)
            if (!res.ok()) return false
            const data = await res.json()
            return (data.memories ?? []).some(
              (m: { key: string; value: string }) => m.key === 'favorite_color' && m.value === value
            )
          },
          { timeout: TIMEOUTS.LONG, intervals: INTERVALS.STANDARD() }
        )
        .toBe(true)
    })

    await test.step('Assert: the memory is visible on the memories page', async () => {
      await openMemories(page)
      await expect(
        page.locator(MEM.item).filter({ hasText: value }).filter({ visible: true })
      ).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
    })
  })

  test('asking to forget a memory asks first: Keep keeps it, Delete removes it', async ({
    page,
  }) => {
    test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG)
    const key = `forget_me_${Date.now()}`
    const value = `forget value ${Date.now()}`
    const keeperKey = `keep_me_${Date.now()}`
    const chat = new ChatHelper(page)
    const modal = page.locator(MEM.deleteModal)
    const listed = page.locator(MEM.item).filter({ hasText: key }).filter({ visible: true })
    const keeper = page.locator(MEM.item).filter({ hasText: keeperKey }).filter({ visible: true })
    const memoryIds: number[] = []
    const chatIds: string[] = []

    const saveMemory = async (memoryKey: string, memoryValue: string) => {
      const created = await page.request.post(`${getApiUrl()}/api/v1/user/memories`, {
        data: { category: 'preferences', key: memoryKey, value: memoryValue },
      })
      expect(created.ok(), `create memory: ${created.status()}`).toBeTruthy()
      memoryIds.push(((await created.json()) as { memory: { id: number } }).memory.id)
    }

    const askToForget = async () => {
      await chat.startNewChat()
      await chat.waitForAnswer(await chat.sendMessage(`Please forget: ${key}`))
      const id = await page.evaluate(() => window.localStorage.getItem('synaplan_active_chat_id'))
      if (id) chatIds.push(id)
      await expect(modal).toBeVisible({ timeout: TIMEOUTS.LONG })
      await expect(modal).toContainText(value)
    }

    try {
      await test.step('Arrange: two saved memories, and the chat open', async () => {
        await saveMemory(key, value)
        await saveMemory(keeperKey, `keep value ${Date.now()}`)
        await openApp(page)
      })

      await test.step('Act: ask to forget one, then Keep', async () => {
        await askToForget()
        await page.locator(MEM.btnDeleteKeep).click()
        await expect(modal).toBeHidden()
      })

      await test.step('Assert: the memory is still listed', async () => {
        await openMemories(page)
        await expect(listed).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
      })

      await test.step('Act: ask again and confirm Delete', async () => {
        await openApp(page)
        await askToForget()
        await page.locator(MEM.btnDeleteConfirm).click()
        await expect(modal).toBeHidden()
      })

      await test.step('Assert: after a reload only the other memory is listed', async () => {
        await openMemories(page)
        await expect(keeper).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
        await expect(listed).toHaveCount(0)
      })
    } finally {
      for (const id of memoryIds) {
        await page.request.delete(`${getApiUrl()}/api/v1/user/memories/${id}`)
      }
      for (const id of new Set(chatIds)) {
        await page.request.delete(`${getApiUrl()}/api/v1/chats/${id}`)
      }
    }
  })
})
