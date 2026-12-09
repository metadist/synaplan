import type { Locator, Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp } from '../helpers/auth'
import { openMemories } from '../helpers/memories'
import { ChatHelper } from '../helpers/chat'
import { TIMEOUTS, INTERVALS, getApiUrl } from '../config/config'

const MEM = selectors.memories

type LoadedMemory = { id: number; key: string; value: string }

/**
 * What an answer does with the person's memories, seen from the chat.
 *
 * The test model's embedding is one constant vector, so every saved memory
 * matches every question and a turn loads up to five of them. Each test
 * therefore starts from an account without memories. Which memories the
 * model received is read from the turn's own stream (`memories_loaded`):
 * the pill under an answer shows the browser's copy, not what the backend
 * sent, so it cannot prove that the next turn read the new value.
 *
 * Every test opens the app before its first API call: the worker's stored
 * access cookie expires after five minutes, and loading the app renews it.
 */
test.describe('@ci Memories in chat', () => {
  test.beforeEach(async ({ page }) => {
    await openApp(page)
    const res = await page.request.get(`${getApiUrl()}/api/v1/user/memories`)
    expect(res.ok(), `list memories: ${res.status()}`).toBeTruthy()
    const data = (await res.json()) as { memories?: { id: number }[] }
    for (const memory of data.memories ?? []) {
      const removed = await page.request.delete(`${getApiUrl()}/api/v1/user/memories/${memory.id}`)
      expect(removed.ok(), `delete memory ${memory.id}: ${removed.status()}`).toBeTruthy()
    }
  })

  test('a memory edited and one deleted under an answer are what the next answer gets', async ({
    page,
  }) => {
    // Two chat turns, an edit and a delete, each against the real Qdrant.
    test.setTimeout(TIMEOUTS.EXTREME * 2)
    const stamp = Date.now()
    const editKey = `pill_edit_${stamp}`
    const dropKey = `pill_drop_${stamp}`
    const oldValue = `teal ${stamp}`
    const newValue = `green ${stamp}`
    const chat = new ChatHelper(page)
    let answer: Locator

    await test.step('Arrange: two saved memories', async () => {
      await saveMemory(page, editKey, oldValue)
      await saveMemory(page, dropKey, `amber ${stamp}`)
    })

    await test.step('Act: ask, and open the memories the answer used', async () => {
      const turn = await askInNewChat(page, chat, 'Which colours do I like?')
      expect(turn.loaded.map((memory) => memory.key).sort()).toEqual([dropKey, editKey].sort())
      answer = turn.answer
      await answer.locator(MEM.btnUsedToggle).click()
      await expect(answer.locator(MEM.itemUsed).filter({ hasText: editKey })).toContainText(
        oldValue
      )
    })

    await test.step('Act: change one memory from under the answer', async () => {
      await answer
        .locator(MEM.itemUsed)
        .filter({ hasText: editKey })
        .locator(MEM.btnUsedEdit)
        .click()
      await expect(page.locator(MEM.formModal)).toBeVisible({ timeout: TIMEOUTS.SHORT })
      await page.locator(MEM.btnModeAdvanced).click()
      await page.locator(MEM.inputValue).fill(newValue)
      await page.locator(MEM.btnSave).click()
      await expect(page.locator(MEM.formModal)).toBeHidden({ timeout: TIMEOUTS.STANDARD })
      await expect(answer.locator(MEM.itemUsed).filter({ hasText: editKey })).toContainText(
        newValue
      )
    })

    await test.step('Act: delete the other one from under the answer', async () => {
      await answer
        .locator(MEM.itemUsed)
        .filter({ hasText: dropKey })
        .locator(MEM.btnUsedDelete)
        .click()
      await page.locator(selectors.dialog.confirmBtn).click()
      await expect(answer.locator(MEM.itemUsed).filter({ hasText: dropKey })).toHaveCount(0, {
        timeout: TIMEOUTS.STANDARD,
      })
    })

    await test.step('Assert: the next answer gets the new value and not the deleted memory', async () => {
      const { loaded } = await askInNewChat(page, chat, 'Which colours do I like?')
      expect(loaded.map((memory) => memory.key)).toEqual([editKey])
      expect(loaded[0].value).toBe(newValue)
    })

    await test.step('Assert: Memories lists the same after a reload', async () => {
      await openMemories(page)
      await expect(
        page.locator(MEM.item).filter({ hasText: editKey }).filter({ visible: true })
      ).toContainText(newValue, { timeout: TIMEOUTS.STANDARD })
      await expect(
        page.locator(MEM.item).filter({ hasText: dropKey }).filter({ visible: true })
      ).toHaveCount(0)
    })
  })

  test('with memories switched off an answer neither uses nor saves one, switched on it does', async ({
    page,
  }) => {
    // Two chat turns, a settings save, and the extractor's round trip.
    test.setTimeout(TIMEOUTS.EXTREME * 2)
    const stamp = Date.now()
    const savedKey = `switch_saved_${stamp}`
    const offKey = `switch_off_${stamp}`
    const onKey = `switch_on_${stamp}`
    const chat = new ChatHelper(page)

    try {
      await test.step('Arrange: a saved memory', async () => {
        await saveMemory(page, savedKey, `saved ${stamp}`)
      })

      await test.step('Act: switch memories off under Settings → Chat', async () => {
        await page.goto('/settings/chat')
        // The form stays disabled until the profile has loaded.
        await expect(page.locator(MEM.toggleEnabled)).toBeEnabled({ timeout: TIMEOUTS.VERY_LONG })
        await expect(page.locator(MEM.toggleEnabled)).toBeChecked()
        await page.locator(MEM.toggleEnabled).uncheck()
        await page.locator(selectors.unsavedBar.save).click()
        await expect(page.locator(selectors.unsavedBar.save)).toBeHidden({
          timeout: TIMEOUTS.STANDARD,
        })
      })

      await test.step('Assert: an answer gets no memory and shows none', async () => {
        await openApp(page)
        const { loaded, answer } = await askInNewChat(
          page,
          chat,
          `Please memorize: ${offKey} = said while off`
        )
        expect(loaded).toEqual([])
        await expect(answer.locator(MEM.sectionUsed)).toHaveCount(0)
      })

      await test.step('Act: Memories says they are off; switch them on there', async () => {
        await page.goto('/memories')
        await page.locator(MEM.btnEnable).click()
        await expect(page.locator(MEM.btnEnable)).toBeHidden({ timeout: TIMEOUTS.STANDARD })
      })

      await test.step('Assert: an answer uses the saved memory again', async () => {
        await openApp(page)
        const { loaded, answer } = await askInNewChat(
          page,
          chat,
          `Please memorize: ${onKey} = said while on`
        )
        expect(loaded.map((memory) => memory.key)).toContain(savedKey)
        await expect(answer.locator(MEM.sectionUsed)).toBeVisible()
      })

      await test.step('Assert: the fact said while on is saved, the one said while off is not', async () => {
        await expect
          .poll(async () => (await memoryKeys(page)).includes(onKey), {
            timeout: TIMEOUTS.LONG,
            intervals: INTERVALS.STANDARD(),
          })
          .toBe(true)
        expect(await memoryKeys(page)).not.toContain(offKey)
      })
    } finally {
      // The journey switches memories back on. This only matters when it
      // stopped half-way; it is not checked, so it cannot hide that failure.
      await page.request.put(`${getApiUrl()}/api/v1/profile`, { data: { memoriesEnabled: true } })
    }
  })
})

async function saveMemory(page: Page, key: string, value: string): Promise<void> {
  const created = await page.request.post(`${getApiUrl()}/api/v1/user/memories`, {
    data: { category: 'preferences', key, value },
  })
  expect(created.ok(), `create memory: ${created.status()}`).toBeTruthy()
}

async function memoryKeys(page: Page): Promise<string[]> {
  const res = await page.request.get(`${getApiUrl()}/api/v1/user/memories`)
  expect(res.ok(), `list memories: ${res.status()}`).toBeTruthy()
  const data = (await res.json()) as { memories?: { key: string }[] }
  return (data.memories ?? []).map((memory) => memory.key)
}

/** Send one message in a new chat; returns the answer and the memories its turn loaded. */
async function askInNewChat(
  page: Page,
  chat: ChatHelper,
  question: string
): Promise<{ answer: Locator; loaded: LoadedMemory[] }> {
  await chat.startNewChat()
  const streamed = page.waitForResponse(
    (res) =>
      res.url().includes('/api/v1/messages/stream') &&
      res.request().method() === 'POST' &&
      res.status() === 200,
    { timeout: TIMEOUTS.LONG }
  )
  const previousCount = await chat.sendMessage(question)
  await chat.waitForAnswer(previousCount)
  const body = await (await streamed).text()
  return { answer: chat.conversationBubbles().nth(previousCount), loaded: loadedMemories(body) }
}

function loadedMemories(body: string): LoadedMemory[] {
  const memories: LoadedMemory[] = []
  for (const line of body.split('\n')) {
    const trimmed = line.trim()
    if (!trimmed.startsWith('data:')) continue
    const payload = trimmed.slice(5).trim()
    if (payload === '' || payload === '[DONE]') continue
    let data: { status?: string; metadata?: { memories?: LoadedMemory[] } }
    try {
      data = JSON.parse(payload) as typeof data
    } catch {
      continue
    }
    if (data.status !== 'memories_loaded') continue
    memories.push(...(data.metadata?.memories ?? []))
  }
  return memories
}
