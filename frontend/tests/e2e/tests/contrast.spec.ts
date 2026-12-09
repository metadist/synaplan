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

// The six pages of decision D12 (UX polish plan). `loaded` renders only once
// the page's data is in, so the audit never measures a loading state; the
// widget page lists one widget, so its status chips are on screen.
const PAGES = [
  { path: '/', loaded: selectors.chat.textInput },
  { path: '/files', loaded: '[data-testid="item-file"], [data-testid="state-empty"]' },
  { path: '/ai/models', loaded: '[data-testid="section-capabilities"]' },
  { path: '/apps', loaded: '[data-testid^="section-apps-"]' },
  { path: '/channels/widgets', loaded: '[data-testid="item-widget"]' },
  { path: '/statistics', loaded: '[data-testid="section-stats"]' },
]

test.describe('@ci Contrast', () => {
  test('the audit keeps an exact failure apart from an approximate one with the same colours', async ({
    page,
  }) => {
    // #777 on white is 4.48:1. Over a gradient the backdrop is only assumed.
    await page.setContent(`
      <div style="background-color:#fff;background-image:linear-gradient(#fff,#fff);padding:8px">
        <span style="color:#777">Over a gradient</span>
      </div>
      <div style="background:#fff;padding:8px"><span style="color:#777">On plain white</span></div>
    `)

    const { failures } = await auditContrast(page)

    expect(failures.map(({ approx, samples }) => ({ approx, samples }))).toEqual([
      { approx: true, samples: ['Over a gradient'] },
      { approx: false, samples: ['On plain white'] },
    ])
  })

  test.describe('the six D12 pages', () => {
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
        for (const { path, loaded } of PAGES) {
          await page.goto(path)
          await expect(page.locator(loaded).first()).toBeVisible({ timeout: TIMEOUTS.STANDARD })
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
})
