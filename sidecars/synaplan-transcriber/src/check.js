/**
 * The /check page: whether this service can work, in sentences an
 * administrator of Jitsi or OpenTalk can act on. It asks Synaplan with the
 * shared secret and adds what this process saw itself. No secret is printed.
 */
const CHECK_ROUTE = '/api/v1/plugins/synascriber/public/transcriber/check'
const SECRET_HEADER = 'X-Transcriber-Secret'
// Synaplan probes Prosody and then the speech server, up to 5 s each, before
// it answers; a shorter wait would blame Synaplan for a slow Prosody.
const TIMEOUT_MS = 15000
const ANSWER_TTL_MS = 10000
const WATCH_EVERY_MS = 10 * 60 * 1000

/**
 * Remembers when a meeting app last called with a key this service refused.
 * A wrong key looks like "nothing happens" from the meeting; /check says it.
 */
export function createRefusals(now = () => new Date()) {
  const last = { jitsi: null, opentalk: null }
  return {
    note(app) {
      last[app] = now().toISOString()
    },
    accepted(app) {
      last[app] = null
    },
    get(app) {
      return last[app]
    },
  }
}

/**
 * Keeps Synaplan's answer for a few seconds and lets concurrent /check
 * requests share one call. /check needs no sign-in, and each answer makes
 * Synaplan probe Prosody and the speech server, so a burst of requests must
 * not turn into a burst of probes.
 */
export function createAnswerCache({ ttlMs = ANSWER_TTL_MS, now = Date.now } = {}) {
  let answer = null
  let at = 0
  let pending = null
  return {
    get(ask) {
      if (answer && now() - at < ttlMs) {
        return Promise.resolve(answer)
      }
      if (!pending) {
        pending = ask()
          .then((result) => {
            answer = result
            at = now()
            return result
          })
          .finally(() => {
            pending = null
          })
      }
      return pending
    },
  }
}

function meetingApp(config) {
  if (config.jitsi) {
    return 'jitsi'
  }
  return config.opentalk ? 'opentalk' : null
}

async function askSynaplan(config, fetchImpl) {
  const app = meetingApp(config)
  try {
    const response = await fetchImpl(`${config.synaplanUrl}${CHECK_ROUTE}?app=${app}`, {
      headers: { [SECRET_HEADER]: config.transcriberSecret, Accept: 'application/json' },
      signal: AbortSignal.timeout(TIMEOUT_MS),
    })
    let body = {}
    try {
      body = await response.json()
    } catch {
      body = {}
    }
    return { status: response.status, body }
  } catch (error) {
    return { status: 0, error: error.message }
  }
}

function synaplanProblem(answer, url) {
  if (answer.status === 0) {
    return `Synaplan at ${url} does not answer (${answer.error}). Check SYNAPLAN_URL and that this machine can reach it.`
  }
  if (answer.status === 403) {
    return 'Synaplan refused the secret. SYNAPLAN_TRANSCRIBER_SECRET must equal "Shared secret with the transcriber" in Synaplan, Admin → Meeting notes → Speech.'
  }
  if (answer.status === 503 && answer.body.error === 'not_configured') {
    return 'Synaplan has no transcriber secret yet. Type it into Admin → Meeting notes → Speech, "Shared secret with the transcriber".'
  }
  if (answer.status === 404) {
    return `Synaplan at ${url} answers, but has no meeting-notes check. Install the meeting-notes plugin, or update Synaplan to the version of this service.`
  }
  return `Synaplan answered HTTP ${answer.status}.`
}

/**
 * @returns {Promise<{status: number, body: object}>} 200 when nothing is wrong, 503 otherwise
 */
export async function checkConnection(config, { refusals = createRefusals(), fetchImpl = fetch, answers = null } = {}) {
  const app = meetingApp(config)
  const problems = []
  const notes = []
  const body = { ok: false, mode: config.mode, synaplan: config.synaplanUrl, problems, notes }

  if (!app) {
    problems.push('This service runs for Element only. The check covers Jitsi and OpenTalk.')
    return { status: 503, body }
  }
  if (!config.transcriberSecret) {
    problems.push('SYNAPLAN_TRANSCRIBER_SECRET is not set.')
    return { status: 503, body }
  }

  const ask = () => askSynaplan(config, fetchImpl)
  const answer = await (answers ? answers.get(ask) : ask())
  body.synaplanAccepts = answer.status === 200
  if (answer.status !== 200) {
    problems.push(synaplanProblem(answer, config.synaplanUrl))
  } else if (app === 'jitsi') {
    if (answer.body.jitsi !== true) {
      problems.push('In Synaplan the Jitsi part is off. Turn on "Show the Meeting notes button in Jitsi" in Admin → Meeting notes → Jitsi.')
    } else if (answer.body.jitsiConnected !== true) {
      problems.push('Synaplan cannot use Jitsi\'s Prosody. Check "Jitsi connection (Prosody)" and "Shared secret with Jitsi" in Synaplan, and SYNASCRIBER_SECRET in Prosody.')
    }
  } else if (answer.body.opentalk !== true) {
    problems.push('In Synaplan the OpenTalk part is off. Turn on "OpenTalk meetings: Synaplan writes the subtitles" in Admin → Meeting notes → OpenTalk.')
  }
  if (answer.status === 200 && answer.body.speechConfigured === false) {
    problems.push('Synaplan has no speech server yet. Set "Speech-to-text server" in Admin → Meeting notes → Speech.')
  } else if (answer.status === 200 && answer.body.speech !== true) {
    notes.push('Synaplan\'s speech server does not answer its /health route. A cloud speech service often has none: if lines appear in a meeting, ignore this.')
  }

  const refused = refusals.get(app)
  if (refused) {
    problems.push(app === 'jitsi'
      ? `Jitsi's bridge called at ${refused} with a token this service refused. Jicofo's "Authorization" header must be "Bearer" and TRANSCRIBER_AUTH_TOKEN.`
      : `OpenTalk called at ${refused} with a key this service refused. The controller's [roomserver.modules.transcription] api_key must equal OPENTALK_INIT_KEY.`)
  }

  body.ok = problems.length === 0
  return { status: body.ok ? 200 : 503, body }
}

/**
 * Asks Synaplan when the service starts and every few minutes after. The log
 * says right away whether the setup works, and Synaplan's plugin page shows
 * when this service last reported in. A result is logged when it changes.
 * Pass the server's refusals: a key the server refused is then a problem
 * here too, as it is on /check.
 */
export function watchConnection(config, { refusals = createRefusals(), fetchImpl = fetch, check = () => checkConnection(config, { refusals, fetchImpl }), log, everyMs = WATCH_EVERY_MS, schedule = setInterval } = {}) {
  if (!meetingApp(config) || !config.transcriberSecret) {
    return { run: async () => {}, stop: () => {} }
  }
  let last = null
  const run = async () => {
    const { body } = await check()
    const lines = body.ok
      ? [`Synaplan check: OK. Synaplan at ${config.synaplanUrl} accepts this service.`]
      : body.problems.map((problem) => `Synaplan check: ${problem}`)
    const text = lines.join('\n')
    if (text !== last) {
      last = text
      lines.forEach((line) => log(line))
    }
  }
  const timer = schedule(() => {
    run().catch(() => {})
  }, everyMs)
  timer?.unref?.()
  run().catch(() => {})
  return { run, stop: () => clearInterval(timer) }
}
