import { createRealtimeAdapter } from './realtime.js'

/**
 * xAI Grok Voice speaks the OpenAI Realtime dialect.
 * The provider does not send a usage tick. Text items are counted here.
 * The session length is the gateway clock, because server VAD bills duration.
 *
 * Three things differ from OpenAI. The transcription model is xAI's own.
 * The caller's finished transcript arrives several times for one item, each
 * time longer. A system item between turns is ignored, so a sentence the
 * voice has to say is handed over as a user item.
 */
export function createXaiAdapter({ apiKey, url, WebSocketImpl } = {}) {
  return createRealtimeAdapter({
    apiKey,
    url: url ?? ((config) => `wss://api.x.ai/v1/realtime?model=${encodeURIComponent(config.model ?? '')}`),
    WebSocketImpl,
    countTextItems: true,
    transcriptionModel: 'grok-transcribe',
    cumulativeFinals: true,
    announces: true,
    announceRole: 'user',
  })
}
