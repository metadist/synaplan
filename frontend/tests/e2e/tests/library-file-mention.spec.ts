import { test, expect } from '../test-setup'
import { getAuthHeaders, openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS, INTERVALS, getApiUrl } from '../config/config'

const CHAT = selectors.chat

/**
 * A question that names a document from the user's library searches it, even
 * though the file was uploaded outside this chat and the sorter picked a plain
 * chat. The answer lists the file under its sources. The same question without
 * the name searches nothing.
 *
 * The test model's sorter never routes a question to the document search, so
 * here the sources can only come from the file name. The file goes in through
 * the API in its own folder; rag-search.spec.ts walks the upload itself.
 *
 * The chat searches the whole library with its default limit of 20 chunks, and
 * the test embedding gives every chunk the same score. The file is only certain
 * to be among the hits while the worker account holds at most 20 chunks; a
 * fresh worker account holds a handful of one-chunk uploads.
 */
test.describe('@ci Library file named in chat', () => {
  test.setTimeout(TIMEOUTS.EXTREME * 2)

  test('naming a library file in a new chat lists it under the answer sources', async ({
    page,
    request,
    credentials,
  }) => {
    const tag = Date.now().toString(36)
    const folderName = `e2e-mention-${tag}`
    const stem = `heron-ledger-${tag}`
    const fileName = `${stem}.txt`
    const headers = await getAuthHeaders(request, credentials)
    const chat = new ChatHelper(page)

    try {
      await test.step('Arrange: a searchable file in its own folder', async () => {
        const upload = await request.post(`${getApiUrl()}/api/v1/files/upload`, {
          headers,
          multipart: {
            'files[]': {
              name: fileName,
              mimeType: 'text/plain',
              buffer: Buffer.from(`The heron ledger ${tag} pays for the zebra crossing.\n`),
            },
            group_key: folderName,
            process_level: 'vectorize',
          },
        })
        expect(upload.ok(), await upload.text()).toBe(true)

        await expect
          .poll(
            async () => {
              const search = await request.post(`${getApiUrl()}/api/v1/rag/search`, {
                headers,
                data: { query: `heron ledger ${tag}`, group_key: folderName },
              })
              const body = (await search.json()) as { results?: unknown[] }
              return body.results?.length ?? 0
            },
            { timeout: TIMEOUTS.EXTREME, intervals: INTERVALS.STANDARD() }
          )
          .toBeGreaterThan(0)
      })

      await openApp(page)

      let named = 0
      await test.step('Act: a new chat asks about the file by its name', async () => {
        await chat.startNewChat()
        named = await chat.sendMessage(`What does ${stem} say about the zebra crossing?`)
        await chat.waitForAnswer(named)
      })

      await test.step('Assert: the answer lists the file under its sources', async () => {
        await expect(
          chat.conversationBubbles().nth(named).locator(CHAT.knowledgeSources)
        ).toContainText(fileName, { timeout: TIMEOUTS.STANDARD })
      })

      await test.step('Assert: the same question without the name has no sources', async () => {
        await chat.startNewChat()
        const previous = await chat.sendMessage('What does it say about the zebra crossing?')
        await chat.waitForAnswer(previous)
        await expect(
          chat.conversationBubbles().nth(previous).locator(CHAT.knowledgeSources)
        ).toHaveCount(0)
      })
    } finally {
      await request.delete(
        `${getApiUrl()}/api/v1/files/groups?group_key=${encodeURIComponent(folderName)}`,
        { headers }
      )
    }
  })
})
