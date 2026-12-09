import path from 'path'
import { fileURLToPath } from 'url'
import type { Request } from '@playwright/test'
import { test, expect } from '../test-setup'
import { selectors } from '../helpers/selectors'
import { openApp } from '../helpers/auth'
import { getRuntimeFeatures } from '../helpers/features'
import { FIXTURE_PATHS } from '../config/test-data'
import { TIMEOUTS } from '../config/config'

const __filename = fileURLToPath(import.meta.url)
const e2eDir = path.join(path.dirname(__filename), '..')
const fixturePath = path.join(e2eDir, FIXTURE_PATHS.RAG_MOST_IMPORTANT)
const fixtureName = path.basename(fixturePath)

const FILES = selectors.files
const CHAT = selectors.chat
const SHARE = selectors.share

/**
 * Knowledge-folder management: create a folder, upload into it, scope a chat
 * to it ("Use in chat"), delete the contained file. Complements
 * rag-search.spec.ts, which covers upload + semantic search but no
 * management actions.
 */
test.describe('@ci File Management', () => {
  // @crossbrowser: file input / upload handling is a classic browser-API
  // divergence (setInputFiles, multipart, drag targets) worth a Gecko check.
  test('@crossbrowser user can create a folder, upload into it, share it, use it in chat and delete the file', async ({
    page,
    request,
  }) => {
    // Upload + vectorization plus create/open/use-in-chat/delete navigations
    // routinely push this past the 60s default under CI load — the recorded
    // flake was always "Test timeout of 60000ms exceeded". Give the same
    // headroom rag-search.spec.ts uses for the upload path.
    test.setTimeout(TIMEOUTS.EXTREME + TIMEOUTS.VERY_LONG)
    const folderName = `e2e-folder-${Date.now()}`

    await test.step('Arrange: open the Files page', async () => {
      await openApp(page)
      await page.locator(selectors.nav.sidebarV2Files).click()
      await page.locator(FILES.page).waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Act: create a new knowledge folder', async () => {
      await page.locator(FILES.btnNewFolder).click()
      const nameInput = page.locator(FILES.inputNewFolderToolbar)
      await nameInput.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await nameInput.fill(folderName)
      await page.locator(FILES.btnNewFolderCreate).click()
      // The new (empty) folder appears as a pending card and is preselected
      // as the upload target.
      await expect(page.locator(FILES.folderCard(folderName))).toBeVisible({
        timeout: TIMEOUTS.SHORT,
      })
    })

    await test.step('Act: upload the fixture into the folder', async () => {
      await page.locator(FILES.fileInput).setInputFiles(fixturePath)
      await page.locator(FILES.uploadButton).click()
    })

    await test.step('Assert: the folder contains the uploaded file', async () => {
      // A freshly created folder is a client-only "pending" card; it becomes a
      // real folder only once the upload+vectorize round-trip finishes and
      // loadFileGroups() refreshes it — at which point its "Use in chat"
      // affordance renders (v-if="!folder.pending"). Wait for that BEFORE
      // entering, otherwise the async post-upload refresh races enterFolder()
      // and bounces the view back to root, so btn-back-to-root never appears.
      await expect(page.locator(FILES.btnUseInChat(folderName))).toBeVisible({
        timeout: TIMEOUTS.VERY_LONG,
      })
      // The upload is over only when its progress bar is gone. The bar fades
      // out and is then removed, so the folder grid jumps up by its height.
      // A click during that jump focuses the card on mousedown but releases
      // below it, and no click fires (Firefox CI: ~9 % of runs).
      await expect(page.locator(FILES.uploadProgress)).toBeHidden({
        timeout: TIMEOUTS.STANDARD,
      })

      await page.locator(FILES.folderCard(folderName)).click()
      // Confirm we actually entered the folder view — btn-back-to-root exists
      // only inside a folder. The file is also listed at root, so asserting the
      // row alone would pass even if navigation silently stayed at root.
      await page
        .locator(FILES.btnBackToRoot)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await page.locator(FILES.table).waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      // Each file renders twice (mobile card + desktop table row, one hidden
      // via CSS) — count only the visible representation.
      await expect(
        page.locator(FILES.fileRow).filter({ hasText: fixtureName }).filter({ visible: true })
      ).toHaveCount(1, { timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: the share button appears when the folder tile is hovered', async () => {
      // Return to the root grid deterministically instead of depending on the
      // in-folder back button (which is absent if a refresh bounced us to root).
      await page.goto('/files')
      await page.locator(FILES.page).waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      const card = page.locator(FILES.folderCard(folderName))
      await card.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })

      const shareButton = page.locator(FILES.btnShareFolder(folderName))
      if (!(await getRuntimeFeatures(request)).iamSharing) {
        // Sharing pinned off for this deployment: the tile must not offer it.
        await expect(shareButton).toHaveCount(0)
        return
      }

      // Same as delete and use-in-chat: hidden until the pointer is on the tile.
      await page.mouse.move(0, 0)
      await expect(shareButton).toHaveCSS('opacity', '0')
      await card.hover()
      await expect(shareButton).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(shareButton).toHaveCSS('opacity', '1')
      // Sibling of the tile button, not nested in it: clicking share must not
      // also open the folder.
      await shareButton.click()
      const dialog = page.locator(SHARE.iamShareModal)
      await expect(dialog).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(dialog).toContainText(folderName)
      await expect(page.locator(FILES.btnBackToRoot)).toHaveCount(0)
      await page.locator(SHARE.iamShareClose).click()
      await expect(dialog).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Act: "Use in chat" opens a chat scoped to the folder', async () => {
      const card = page.locator(FILES.folderCard(folderName))
      await card.waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await card.hover()
      await page.locator(FILES.btnUseInChat(folderName)).click({ force: true })
      await page.locator(CHAT.textInput).waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
    })

    await test.step('Assert: the knowledge-folder pill shows the folder', async () => {
      await page.locator(CHAT.plusToggle).click()
      const panel = page.locator(CHAT.plusPanel)
      await panel.waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      await expect(panel.locator(CHAT.knowledgeFolderBtn)).toContainText(folderName, {
        timeout: TIMEOUTS.STANDARD,
      })
    })

    const fileRow = page
      .locator(FILES.fileRow)
      .filter({ hasText: fixtureName })
      .filter({ visible: true })
    const openDeleteConfirm = async () => {
      await fileRow.waitFor({ state: 'visible', timeout: TIMEOUTS.VERY_LONG })
      await fileRow.locator(FILES.btnDeleteFile).click()
      await page
        .locator(selectors.confirmDialog.accept)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
    }

    await test.step('Act: Enter on a focused Cancel keeps the file', async () => {
      await page.goto('/files')
      await page.locator(FILES.page).waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await page.locator(FILES.folderCard(folderName)).click()
      await openDeleteConfirm()
      // The dialog does not move focus; reach Cancel directly instead of
      // counting Tab stops through the page behind it.
      await page.locator(selectors.confirmDialog.cancel).focus()
      await page.keyboard.press('Enter')

      await expect(page.locator(selectors.confirmDialog.accept)).toBeHidden()
      await expect(fileRow).toHaveCount(1)
    })

    await test.step('Act: holding Enter on the trash button opens the dialog only', async () => {
      const deletes: string[] = []
      const onRequest = (request: Request) => {
        if (request.method() === 'DELETE') deletes.push(request.url())
      }
      page.on('request', onRequest)
      await fileRow.locator(FILES.btnDeleteFile).focus()
      await page.keyboard.down('Enter')
      await page
        .locator(selectors.confirmDialog.accept)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.SHORT })
      // A second down without an up is the browser's auto-repeat (event.repeat).
      await page.keyboard.down('Enter')
      await page.keyboard.down('Enter')
      await page.keyboard.up('Enter')
      await page.locator(selectors.confirmDialog.cancel).click()
      await expect(page.locator(selectors.confirmDialog.accept)).toBeHidden()
      page.off('request', onRequest)

      expect(deletes).toEqual([])
      await expect(fileRow).toHaveCount(1)
    })

    await test.step('Act: delete the file inside the folder with Enter', async () => {
      await openDeleteConfirm()
      await page.keyboard.press('Enter')
    })

    await test.step('Assert: the folder is empty and disappears from the root grid', async () => {
      await page
        .locator(FILES.stateEmptyFolder)
        .waitFor({ state: 'visible', timeout: TIMEOUTS.STANDARD })
      await page.locator(FILES.btnBackToRoot).click()
      await expect(page.locator(FILES.folderCard(folderName))).toHaveCount(0, {
        timeout: TIMEOUTS.STANDARD,
      })
    })
  })
})
