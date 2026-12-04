/** What a typed message brings along from the composer besides text and files. */
export interface TypedComposer {
  quote?: { text: string; messageId?: number }
  folder?: string
}

/** The control frames a client sends on the live voice socket besides audio. */
export function liveVoiceControls(socket: WebSocket): {
  sendEnd: () => void
  sendArtifactShown: (messageId: number) => void
  sendText: (id: string, text: string, fileIds: number[], composer?: TypedComposer) => boolean
} {
  const send = (frame: Record<string, unknown>): boolean => {
    if (socket.readyState !== WebSocket.OPEN) return false
    socket.send(JSON.stringify(frame))
    return true
  }
  return {
    sendEnd: () => void send({ type: 'end' }),
    sendArtifactShown: (messageId) => void send({ type: 'artifact_shown', messageId }),
    sendText: (id, text, fileIds, composer = {}) =>
      send({ type: 'text', id, text, fileIds, ...composer }),
  }
}
