import { onMounted, onUnmounted } from 'vue'
import { endWidgetTest } from '@/services/api/widgetTestMode'

/**
 * Keeps the promise of the test tab: what was written there is deleted when
 * the test ends, whether it is closed, replaced, left by navigation or by
 * closing the browser tab. If the request does not get through, the server's
 * hourly clean-up deletes the test.
 */
export function useWidgetTestSession() {
  let running: { widgetId: string; sessionId: string } | null = null

  const end = (pageIsLeaving: boolean) => {
    if (!running) return
    endWidgetTest(running.widgetId, running.sessionId, pageIsLeaving).catch(() => undefined)
  }

  const endTest = () => {
    end(false)
    running = null
  }

  const startTest = (widgetId: string, sessionId: string) => {
    endTest()
    running = { widgetId, sessionId }
  }

  // The browser may bring the page back with the test still open, so it stays running.
  const onPageHide = () => end(true)

  onMounted(() => window.addEventListener('pagehide', onPageHide))
  onUnmounted(() => {
    window.removeEventListener('pagehide', onPageHide)
    endTest()
  })

  return { startTest, endTest }
}
