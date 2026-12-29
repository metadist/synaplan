#!/usr/bin/env node

// Advisory gate for one Go module. Run it in the module's folder.
//
// It runs govulncheck and fails when the code calls a vulnerable function of
// a module it requires. That is the Go counterpart of `composer audit` and
// `npm audit`: without it such an advisory arrives as an alert after the
// merge.
//
// Two kinds of finding do not fail the job:
//
// - A vulnerable function the code never calls. govulncheck lists the module
//   or the package and says so; its own exit code ignores these too.
// - A finding in the standard library. The job's Go is the newest patch the
//   runner offers, while the image is built from a pinned golang digest, so
//   this scan cannot tell which patch ships. It is printed as a warning: the
//   fix is a newer golang image, not a change in this module.
//
// A scan that did not run fails the job. Nothing is retried.

import { spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { pathToFileURL } from 'node:url'

// The scanner is pinned, like every other tool in CI. Go checks the download
// against its checksum database.
export const GOVULNCHECK = 'golang.org/x/vuln/cmd/govulncheck@v1.11.0'

const STANDARD_LIBRARY = 'stdlib'

/**
 * govulncheck writes one JSON object after the other, each over several
 * lines. This reads them in order.
 *
 * @param {string} text
 * @returns {object[]}
 */
export const readMessages = (text) => {
  const messages = []
  let depth = 0
  let start = -1
  let inString = false
  let escaped = false

  for (let i = 0; i < text.length; i++) {
    const char = text[i]
    if (inString) {
      if (escaped) {
        escaped = false
      } else if (char === '\\') {
        escaped = true
      } else if (char === '"') {
        inString = false
      }
      continue
    }
    if (char === '"') {
      inString = true
    } else if (char === '{') {
      if (depth === 0) {
        start = i
      }
      depth++
    } else if (char === '}') {
      depth--
      if (depth < 0) {
        throw new Error('the report closes an object it never opened')
      }
      if (depth === 0) {
        messages.push(JSON.parse(text.slice(start, i + 1)))
        start = -1
      }
    } else if (depth === 0 && char.trim() !== '') {
      throw new Error('the report holds text outside its objects')
    }
  }
  if (depth !== 0 || inString) {
    throw new Error('the report ends in the middle of an object')
  }

  return messages
}

/**
 * Sorts the findings of one report.
 *
 * @param {object[]} messages
 * @returns {{ blocking: object[], toolchain: object[], uncalled: number }}
 */
export const judge = (messages) => {
  if (!messages.some((message) => message.config)) {
    throw new Error('the report has no config message, so it is not a govulncheck report')
  }

  const summaries = new Map()
  for (const message of messages) {
    if (message.osv?.id) {
      summaries.set(message.osv.id, message.osv.summary ?? '')
    }
  }

  const called = new Map()
  const uncalled = new Set()
  for (const message of messages) {
    const finding = message.finding
    if (!finding) {
      continue
    }
    const symbol = finding.trace?.[0]
    if (!symbol?.module) {
      throw new Error(`finding ${finding.osv ?? '(no id)'} names no module`)
    }
    const key = `${finding.osv} ${symbol.module}`
    if (!symbol.function) {
      uncalled.add(key)
      continue
    }
    if (called.has(key)) {
      continue
    }
    called.set(key, {
      id: finding.osv,
      module: symbol.module,
      version: symbol.version ?? '',
      fixed: finding.fixed_version ?? '',
      symbol: [symbol.package, symbol.receiver, symbol.function].filter(Boolean).join('.'),
      summary: summaries.get(finding.osv) ?? '',
    })
  }

  const findings = [...called.values()]
  return {
    blocking: findings.filter((finding) => finding.module !== STANDARD_LIBRARY),
    toolchain: findings.filter((finding) => finding.module === STANDARD_LIBRARY),
    uncalled: [...uncalled].filter((key) => !called.has(key)).length,
  }
}

/** @param {{ id: string, module: string, version: string, fixed: string, symbol: string, summary: string }} finding */
export const describe = (finding) => {
  const fix = finding.fixed ? `fixed in ${finding.fixed}` : 'no fixed version yet'
  const summary = finding.summary ? `: ${finding.summary}` : ''
  return `${finding.id} in ${finding.module}@${finding.version}, ${fix}${summary} (the code calls ${finding.symbol})`
}

const scan = () => {
  const run = spawnSync('go', ['run', GOVULNCHECK, '-format', 'json', './...'], {
    encoding: 'utf8',
    maxBuffer: 256 * 1024 * 1024,
    stdio: ['ignore', 'pipe', 'inherit'],
  })
  if (run.error) {
    throw new Error(`govulncheck did not start: ${run.error.message}`)
  }
  if (run.status !== 0) {
    throw new Error(`govulncheck ended with status ${run.status}`)
  }
  return run.stdout
}

const main = (args) => {
  const reportAt = args.indexOf('--report')
  if (args.length > 0 && (reportAt !== 0 || args.length !== 2)) {
    console.error('usage: go-advisory-gate.mjs [--report <govulncheck -format json output>]')
    return 2
  }

  let verdict
  try {
    verdict = judge(readMessages(reportAt === 0 ? readFileSync(args[1], 'utf8') : scan()))
  } catch (error) {
    console.error(`go-advisory-gate: ${error.message}`)
    return 2
  }

  for (const finding of verdict.toolchain) {
    console.log(
      `::warning::Go standard library: ${describe(finding)}. Move to a newer golang image.`
    )
  }
  for (const finding of verdict.blocking) {
    console.log(`::error::${describe(finding)}`)
  }
  if (verdict.uncalled > 0) {
    console.log(`Advisories whose vulnerable code is never called: ${verdict.uncalled}.`)
  }
  if (verdict.blocking.length > 0) {
    console.log(`Reachable advisories in required modules: ${verdict.blocking.length}.`)
    return 1
  }

  console.log('No reachable advisory in a required module.')
  return 0
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  process.exit(main(process.argv.slice(2)))
}
