/** The control frames a client sends on the live voice socket besides audio. */
export function liveVoiceControls(socket: WebSocket): {
  sendEnd: () => void
  sendArtifactShown: (messageId: number) => void
} {
  const send = (frame: Record<string, unknown>) => {
    if (socket.readyState === WebSocket.OPEN) socket.send(JSON.stringify(frame))
  }
  return {
    sendEnd: () => send({ type: 'end' }),
    sendArtifactShown: (messageId) => send({ type: 'artifact_shown', messageId }),
  }
}
