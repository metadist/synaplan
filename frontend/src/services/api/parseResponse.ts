/**
 * Validates a backend answer against its schema and accepts a code this build
 * does not know yet.
 *
 * An installed mobile app can be older than the server it talks to. A new
 * account level or status on the server used to fail the enum of that one
 * field, and with it the whole answer: a list with one such row looked empty.
 * A text value outside its enum is therefore kept as it is. A missing field, a
 * wrong type, an unknown literal, and an unknown union branch still fail.
 *
 * Such a value is outside the TypeScript type of its field, so code that shows
 * a code needs a fallback for one it does not know. What an account may do is
 * decided by the server, never by such a value.
 */
import { z } from 'zod'

type Path = readonly PropertyKey[]
type Container = Record<PropertyKey, unknown>

interface UnknownCode {
  path: Path
  value: string
  /** A value the enum accepts. It stands in while the rest is validated. */
  standIn: string
}

function containerAt(root: unknown, path: Path): Container | null {
  let current: unknown = root
  for (const key of path.slice(0, -1)) {
    if (typeof current !== 'object' || current === null) return null
    current = (current as Container)[key]
  }
  return typeof current === 'object' && current !== null ? (current as Container) : null
}

/** The unknown code behind an issue, or null when the issue is anything else. */
function unknownCode(issue: z.core.$ZodIssue, data: unknown): UnknownCode | null {
  // A literal reports the same issue code with its single value. It is a fixed
  // part of the contract (`success: true`), not a list that grows.
  if (issue.code !== 'invalid_value' || issue.values.length < 2) return null
  const standIn = issue.values[0]
  if (typeof standIn !== 'string' || issue.path.length === 0) return null
  const value = containerAt(data, issue.path)?.[issue.path[issue.path.length - 1]]
  return typeof value === 'string' && value !== '' ? { path: issue.path, value, standIn } : null
}

function replaceAt(root: unknown, path: Path, expected: string, next: string): boolean {
  const container = containerAt(root, path)
  const key = path[path.length - 1]
  if (!container || container[key] !== expected) return false
  container[key] = next
  return true
}

/**
 * @param source names the answer in the log, usually the endpoint
 * @throws {z.ZodError} when the answer differs in more than unknown codes
 */
export function parseResponse<S extends z.ZodType>(
  schema: S,
  data: unknown,
  source: string
): z.output<S> {
  const strict = schema.safeParse(data)
  if (strict.success) return strict.data

  const unknown: UnknownCode[] = []
  for (const issue of strict.error.issues) {
    const code = unknownCode(issue, data)
    if (!code) throw strict.error
    unknown.push(code)
  }

  const known = structuredClone(data)
  for (const { path, value, standIn } of unknown) {
    if (!replaceAt(known, path, value, standIn)) throw strict.error
  }
  const tolerant = schema.safeParse(known)
  if (!tolerant.success) throw strict.error

  for (const { path, value, standIn } of unknown) {
    if (!replaceAt(tolerant.data, path, standIn, value)) throw strict.error
  }
  const codes = unknown.map(({ path, value }) => `${String(path[path.length - 1])}=${value}`)
  // The first argument is a format string, so it stays constant.
  console.warn('Unknown values in an answer, kept as they are:', source, [...new Set(codes)])
  return tolerant.data
}
