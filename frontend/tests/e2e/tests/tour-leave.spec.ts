import { test, expect } from '../test-setup'
import { openApp } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS } from '../config/config'

test.describe('@ci Guided tours', () => {
  test('J-UP-4: a tour ends when its page is left, and ? starts it again', async ({ page }) => {
    await openApp(page)
    await page.locator(selectors.nav.sidebarV2Files).click()
    await expect(page.locator(selectors.files.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

    const popover = page.locator(selectors.tour.popover)
    await page.locator(selectors.tour.pageHelp).click()
    await expect(popover).toBeVisible({ timeout: TIMEOUTS.SHORT })

    // History leaves the page without touching the overlay, which would close the tour by itself.
    await page.goBack({ waitUntil: 'commit' })
    await expect(page.locator(selectors.files.page)).toHaveCount(0, { timeout: TIMEOUTS.STANDARD })
    await expect(popover).toHaveCount(0, { timeout: TIMEOUTS.SHORT })
    await expect(page.locator('body')).not.toHaveClass(/driver-active/)

    await page.goForward({ waitUntil: 'commit' })
    await expect(page.locator(selectors.files.page)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await page.locator(selectors.tour.pageHelp).click()
    await expect(popover).toBeVisible({ timeout: TIMEOUTS.SHORT })
    await page.locator(selectors.tour.end).click()
    await expect(popover).toHaveCount(0, { timeout: TIMEOUTS.SHORT })
  })
})
