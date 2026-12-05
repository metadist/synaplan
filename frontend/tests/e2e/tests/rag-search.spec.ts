import { test, expect } from '../test-setup'
import { getAuthHeaders, openApp } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { FIXTURE_PATHS } from '../config/test-data'
import { TIMEOUTS, INTERVALS, getApiUrl } from '../config/config'
import { readFileSync } from 'fs'
import path from 'path'
import { fileURLToPath } from 'url'

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)
const e2eDir = path.join(__dirname, '..')
const ragFixturePath = path.join(e2eDir, FIXTURE_PATHS.RAG_MOST_IMPORTANT)
const RAG_SEARCH_PHRASE = readFileSync(ragFixturePath, 'utf-8').trim()

const FILES = selectors.files
const RAG = selectors.rag
const NAV = selectors.nav

test.describe('@ci Files & Search (§4.8)', () => {
  test('sidebar links the two knowledge-base surfaces', async ({ page }) => {
    await openApp(page)

    await test.step('Files page shows the library links', async () => {
      await page.goto('/files')
      await expect(page.locator(FILES.linkBrowse)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Search link navigates to /files/search', async () => {
      await page.locator(FILES.linkSearch).click()
      await expect(page).toHaveURL(/\/files\/search/, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(RAG.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Browse link navigates back to /files', async () => {
      await page.locator(FILES.linkBrowse).click()
      await expect(page).toHaveURL(/\/files$/, { timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(FILES.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    })
  })
})

/**
 * Full flow: create a folder, upload a file into it, search that folder until
 * the file's text comes back. VECTORIZE default is set to TestProvider (-2) by
 * globalSetup (global: true), so vectorization works without real AI / Ollama.
 *
 * The test embedding is one constant vector: every chunk of the account matches
 * every query with the same score, so a hit proves nothing about which file it
 * came from. The run's own folder and a marker only this upload carries make the
 * hit this file's text and not a chunk an earlier upload left behind.
 */
test.describe('@ci @smoke RAG Semantic Search', () => {
  test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG + TIMEOUTS.STANDARD)

  test('semantic search in a folder returns the text uploaded there (TestProvider embeddings)', async ({
    page,
    request,
    credentials,
  }) => {
    const tag = Date.now().toString(36)
    const folderName = `e2e-rag-${tag}`
    const marker = `Marker ${tag}`
    const file = {
      name: `rag-${tag}.txt`,
      mimeType: 'text/plain',
      buffer: Buffer.from(`${RAG_SEARCH_PHRASE}\n${marker}\n`),
    }
    const headers = await getAuthHeaders(request, credentials)

    try {
      await openApp(page)

      await test.step('Arrange: a new folder on the Files page', async () => {
        await page.locator(NAV.sidebarV2Files).click()
        await page.locator(FILES.page).waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
        await page.locator(FILES.btnNewFolder).click()
        const nameInput = page.locator(FILES.inputNewFolderToolbar)
        await nameInput.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
        await nameInput.fill(folderName)
        await page.locator(FILES.btnNewFolderCreate).click()
        await expect(page.locator(FILES.folderCard(folderName))).toBeVisible({
          timeout: TIMEOUTS.SHORT,
        })
      })

      await test.step('Act: upload the file into the folder (vectorize)', async () => {
        await page.locator(FILES.fileInput).setInputFiles(file)
        await page.locator(FILES.uploadButton).click()
        // The pending folder card turns into a real folder once the upload
        // and its vectorization have finished; only then does it offer "Use in chat".
        await expect(page.locator(FILES.btnUseInChat(folderName))).toBeAttached({
          timeout: TIMEOUTS.VERY_LONG,
        })
      })

      await test.step('Act: search that folder for the phrase', async () => {
        await page.locator(FILES.linkSearch).click()
        await page.locator(RAG.page).waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
        await page.locator(RAG.queryInput).fill(RAG_SEARCH_PHRASE)
        await page.locator(RAG.groupKeyInput).fill(folderName)
      })

      await test.step('Assert: the hit is the uploaded text', async () => {
        const errorToast = page.locator(selectors.notification.error)
        const results = page.locator(RAG.resultItem)

        await expect
          .poll(
            async () => {
              await page.locator(RAG.searchButton).click()
              await page.locator(RAG.searchSummary).waitFor({
                state: 'visible',
                timeout: TIMEOUTS.STANDARD,
              })

              const fatal = errorToast.filter({
                hasNotText: /no results found/i,
              })
              if ((await fatal.count()) > 0) {
                const t = await fatal.first().textContent()
                throw new Error(`RAG search failed: ${t?.trim() ?? 'error toast'}`)
              }

              return results.count()
            },
            {
              timeout: TIMEOUTS.EXTREME,
              intervals: INTERVALS.STANDARD(),
            }
          )
          .toBeGreaterThan(0)
        await expect(results.first()).toContainText(marker)
      })
    } finally {
      await request.delete(
        `${getApiUrl()}/api/v1/files/groups?group_key=${encodeURIComponent(folderName)}`,
        { headers }
      )
    }
  })
})
