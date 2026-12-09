import { test, expect } from '../test-setup'
import { auditContrast, describeFailure, type ContrastReport } from '../helpers/contrastAudit'
import { createWidgetViaApi, deleteWidgetViaApi } from '../helpers/widget'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS } from '../config/config'

const THEMES = [
  { mode: 'light', dark: false, oled: false },
  { mode: 'dark', dark: true, oled: false },
  { mode: 'oled', dark: true, oled: true },
] as const

// The six pages of decision D12 (UX polish plan). The widget page lists one
// widget, so its status chips are on screen.
const PAGES = [
  { path: '/', ready: selectors.chat.textInput },
  { path: '/files', ready: '[data-testid="section-files-list"]' },
  { path: '/ai/models', ready: selectors.models.page },
  { path: '/apps', ready: selectors.apps.page },
  { path: '/channels/widgets', ready: '[data-testid="item-widget"]' },
  { path: '/statistics', ready: '[data-testid="section-stats"]' },
]

test.describe('@ci Contrast', () => {
  let widgetId: string | null = null

  test.beforeEach(async ({ request, credentials }) => {
    widgetId = (await createWidgetViaApi(request, credentials, 'Contrast check')).widgetId
  })

  test.afterEach(async ({ request, credentials }) => {
    if (widgetId) await deleteWidgetViaApi(request, credentials, widgetId)
    widgetId = null
  })

  for (const theme of THEMES) {
    test(`J-UP-3: text on the six D12 pages meets AA in ${theme.mode}`, async ({ page }) => {
      await page.addInitScript((mode) => localStorage.setItem('theme', mode), theme.mode)
      const reports: ContrastReport[] = []
      for (const { path, ready } of PAGES) {
        await page.goto(path)
        await expect(page.locator(ready).first()).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        const report = await auditContrast(page)
        const classes = report.theme.split(' ')
        expect(classes.includes('dark'), `${path}: dark class`).toBe(theme.dark)
        expect(classes.includes('theme-oled'), `${path}: OLED class`).toBe(theme.oled)
        expect(report.checked, `${path}: text elements audited`).toBeGreaterThan(10)
        reports.push(report)
      }

      // A pair composited over an assumed page colour is reported, not failed
      // (plan risk table: until three green runs prove it stable).
      const lines = (approx: boolean) =>
        reports.flatMap((report) =>
          report.failures
            .filter((failure) => failure.approx === approx)
            .map((failure) => `${report.url} ${describeFailure(failure)}`)
        )
      const approximate = lines(true)
      if (approximate.length > 0) {
        test.info().annotations.push({
          type: 'contrast-approximate',
          description: approximate.join('\n'),
        })
      }
      expect(lines(false), `Text below WCAG AA in ${theme.mode}`).toEqual([])
    })
  }
})
