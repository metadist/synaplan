/**
 * Provider errors that cost a moment of audio and not the call. OpenAI drops
 * an audio append that arrives faster than real time and keeps the session.
 */
const DROPPED_AUDIO_CODES = new Set(['input_audio_rate_limit_exceeded'])

export function isDroppedAudio(detail) {
  return DROPPED_AUDIO_CODES.has(String(detail?.code ?? ''))
}
