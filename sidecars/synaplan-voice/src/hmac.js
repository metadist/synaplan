import { createHmac, timingSafeEqual } from 'node:crypto'

// The leading "v2" keeps this text from ever matching the older
// timestamp-and-body form, which Synaplan still accepts from older gateways.
const signedText = (timestamp, method, path, body) => `v2\n${timestamp}\n${method}\n${path}\n${body}`

export function sign(secret, method, path, body, now = Date.now()) {
  const timestamp = String(Math.floor(now / 1000))
  const signature = createHmac('sha256', secret).update(signedText(timestamp, method, path, body)).digest('hex')
  return { timestamp, signature }
}

export function verify(secret, timestamp, signature, method, path, body, now = Date.now()) {
  if (!secret || !/^\d+$/.test(timestamp) || !signature) return false
  if (Math.abs(Math.floor(now / 1000) - Number(timestamp)) > 60) return false
  const expected = createHmac('sha256', secret).update(signedText(timestamp, method, path, body)).digest('hex')
  const left = Buffer.from(expected)
  const right = Buffer.from(String(signature).toLowerCase())
  if (left.length !== right.length) return false
  return timingSafeEqual(left, right)
}
