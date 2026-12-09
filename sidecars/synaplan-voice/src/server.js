import http from 'node:http'
import { WebSocketServer } from 'ws'
import { adapterFor } from './adapters/index.js'
import { handleConnection } from './session.js'

export const MAX_PAYLOAD_BYTES = 512 * 1024

export function createServer(options = {}) {
  const deps = {
    synaplanUrl: options.synaplanUrl ?? process.env.SYNAPLAN_URL ?? 'http://backend',
    secret: options.secret ?? process.env.LIVE_VOICE_GATEWAY_SECRET ?? '',
    allowedOrigins: options.allowedOrigins ?? process.env.LIVE_VOICE_ALLOWED_ORIGINS ?? '',
    tickSeconds: options.tickSeconds ?? process.env.TICK_SECONDS ?? 15,
    idleSeconds: options.idleSeconds ?? process.env.IDLE_SECONDS ?? 120,
    reconnectGraceMs: options.reconnectGraceMs,
    artifactPollMs: options.artifactPollMs,
    artifactShownWaitMs: options.artifactShownWaitMs,
    pingMs: options.pingMs,
    finalUsageMs: options.finalUsageMs,
    muteTailMs: options.muteTailMs,
    callerHoldMs: options.callerHoldMs,
    preambleHoldMs: options.preambleHoldMs,
    fetch: options.fetch ?? globalThis.fetch,
    adapterFor: options.adapterFor ?? ((provider, model) => adapterFor(provider, process.env, model)),
    openaiApiKey: options.openaiApiKey ?? process.env.OPENAI_API_KEY ?? '',
    liveHttpUrl: options.liveHttpUrl,
    realtimeHttpUrl: options.realtimeHttpUrl,
    sidebandUrlFor: options.sidebandUrlFor,
    WebSocketImpl: options.WebSocketImpl,
    log: options.log ?? ((fields) => {
      console.log(JSON.stringify({ service: 'synaplan-voice', ...fields }))
    }),
  }

  const server = http.createServer((req, res) => {
    if (req.url === '/health') {
      res.writeHead(200, { 'content-type': 'application/json' })
      res.end(JSON.stringify({ ok: true }))
      return
    }
    res.writeHead(404)
    res.end()
  })

  // A PCM chunk is a few KB and an SDP offer stays well below this.
  const wss = new WebSocketServer({ server, path: '/voice/ws', maxPayload: MAX_PAYLOAD_BYTES })
  wss.on('connection', (socket, request) => handleConnection(socket, request, deps))
  wss.on('error', (error) => deps.log({ event: 'server_error', error: error?.code ?? 'unknown' }))
  server.on('error', (error) => deps.log({ event: 'server_error', error: error?.code ?? 'unknown' }))
  return server
}
