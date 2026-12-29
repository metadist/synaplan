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
// - A finding in the standard library. It is printed as a warning: the fix
//   is a newer golang image, not a change in this module.
//
// With `--image <golang image>` the scan runs inside that image, on the
// module mounted read-only. CI passes the image the binary is built from, by
// digest, so the standard library it reads is the patch that ships. The Go
// the job set up is the newest patch of the release, which may already hold
// a fix the shipped binary lacks. Without `--image` the scan uses the local
// Go, for a look at one's own machine.
//
// A scan that did not run fails the job. Nothing is retried.

import { spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { pathToFileURL } from 'node:url'

// The scanner is pinned, like every other tool in CI. Go checks the download
// against its checksum database.
export const GOVULNCHECK = 'golang.org/x/vuln/cmd/govulncheck@v1.11.0'

const STANDARD_LIBRARY = 'stdlib'

/** An image named by digest, so the scan cannot run in another one than the build. */
export const PINNED_IMAGE = /^[A-Za-z0-9][A-Za-z0-9._/:-]*@sha256:[0-9a-f]{64}$/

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

/**
 * The command that scans the module in the current folder: with the local
 * Go, or with the Go of an image.
 *
 * @param {string | undefined} image
 * @param {string} folder
 * @returns {[string, string[]]}
 */
export const scanCommand = (image, folder) => {
  const scanner = ['run', GOVULNCHECK, '-format', 'json', './...']
  if (image === undefined) {
    return ['go', scanner]
  }
  return [
    'docker',
    [
      'run',
      '--rm',
      '--volume',
      `${folder}:/module:ro`,
      '--workdir',
      '/module',
      image,
      'go',
      ...scanner,
    ],
  ]
}

const scan = (image) => {
  const [command, args] = scanCommand(image, process.cwd())
  const run = spawnSync(command, args, {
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
  const [option, value] = args
  const known = args.length === 0 || (args.length === 2 && ['--report', '--image'].includes(option))
  if (!known) {
    console.error(
      'usage: go-advisory-gate.mjs [--image <golang image@sha256:…> | --report <govulncheck -format json output>]'
    )
    return 2
  }
  if (option === '--image' && !PINNED_IMAGE.test(value)) {
    console.error(`go-advisory-gate: ${JSON.stringify(value)} is not an image named by its digest`)
    return 2
  }

  let verdict
  try {
    const text =
      option === '--report'
        ? readFileSync(value, 'utf8')
        : scan(option === '--image' ? value : undefined)
    verdict = judge(readMessages(text))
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
