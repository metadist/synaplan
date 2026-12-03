import type { LiveVoiceSocketHandlers } from './audio'

type Handler = (...args: unknown[]) => void

/**
 * The handlers of one call. After that call ended or another one started,
 * a late frame from its socket does nothing.
 */
export function whileCurrent(
  current: () => boolean,
  handlers: LiveVoiceSocketHandlers
): LiveVoiceSocketHandlers {
  const guarded: Record<string, Handler> = {}
  for (const [name, handler] of Object.entries(handlers)) {
    guarded[name] = (...args) => {
      if (current()) (handler as Handler)(...args)
    }
  }
  return guarded as unknown as LiveVoiceSocketHandlers
}
