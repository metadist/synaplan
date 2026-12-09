import type { LivePhase } from './machine'

function isTalkPhase(phase: LivePhase): boolean {
  return phase === 'listening' || phase === 'thinking' || phase === 'speaking'
}

/**
 * The phase the orb draws. While a typed message is being answered the orb
 * thinks, whatever audio still plays, so the person sees their message is
 * worked on.
 */
export function liveShownPhase(phase: LivePhase, working: boolean): LivePhase {
  return working && isTalkPhase(phase) ? 'thinking' : phase
}

/**
 * The i18n keys of the line under the orb and of its hint. A call that is
 * being dialed again says so instead of looking like a first connect. An interrupted
 * microphone outranks listening, thinking and speaking: whatever the call
 * does, the person is not heard until it is back. A typed message that is
 * being answered comes next: audio that still arrives must not hide that
 * the message is worked on.
 */
export function liveStatusKeys(input: {
  phase: LivePhase
  wrappingUp: boolean
  micInterrupted: boolean
  redialing: boolean
  terminalKey: string
  working?: boolean
}): { status: string; hint: string } {
  const { phase } = input
  if (phase === 'connecting' && input.redialing) {
    return {
      status: 'chatInput.liveVoice.reconnecting',
      hint: 'chatInput.liveVoice.reconnectingHint',
    }
  }
  if (phase === 'connecting') {
    return {
      status: 'chatInput.liveVoice.connecting',
      hint: 'chatInput.liveVoice.connectingHint',
    }
  }
  if (phase === 'ended') return { status: input.terminalKey, hint: '' }
  if (phase === 'ending') {
    return {
      status: input.wrappingUp ? 'chatInput.liveVoice.wrappingUp' : 'chatInput.liveVoice.ending',
      hint: '',
    }
  }
  if (input.micInterrupted && phase !== 'idle') {
    return {
      status: 'chatInput.liveVoice.micInterrupted',
      hint: 'chatInput.liveVoice.micInterruptedHint',
    }
  }
  if (input.working && isTalkPhase(phase)) {
    return { status: 'chatInput.liveVoice.working', hint: '' }
  }
  if (phase === 'thinking') return { status: 'chatInput.liveVoice.thinking', hint: '' }
  if (phase === 'speaking') return { status: 'chatInput.liveVoice.speaking', hint: '' }
  return { status: 'chatInput.liveVoice.listening', hint: '' }
}
