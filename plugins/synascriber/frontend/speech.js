// The speech part of the admin page: which kind of speech server, how
// carefully it listens, the words it should expect, the languages meetings
// offer, and a short test recording through all of it.

const FIELD =
  'mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]'
const AUTO = 'auto'
const RECORD_SECONDS = 10
const MAX_SECONDS = 30
const RATE = 16000
const QUIET = 'txt-secondary text-sm'
const ALERT = 'text-sm text-red-600 dark:text-red-400'

function select(h, id, options, current) {
  const node = h('select', { class: FIELD, id })
  for (const [value, text] of options) {
    const option = h('option', { value, text })
    if (value === current) option.selected = true
    node.appendChild(option)
  }
  return node
}

function labelled(h, id, label, field, help) {
  return h('div', {}, [
    h('label', { class: QUIET, for: id, text: label }),
    field,
    help ? h('p', { class: QUIET, text: help }) : null,
  ])
}

function checkbox(h, id, label, checked) {
  const input = h('input', { type: 'checkbox', id })
  input.checked = checked
  return {
    input,
    node: h('label', { class: 'inline-flex items-center gap-2 txt-primary text-sm', for: id }, [
      input,
      h('span', { text: label }),
    ]),
  }
}

/**
 * The kind of speech server, its model (APIs only: whisper.cpp loads one at
 * start), the quality preset (whisper.cpp only) and the words to expect.
 */
export function serverFields(h, s, t, maxWords) {
  const server = select(
    h,
    'syn-stt-server',
    [
      ['whispercpp', t('stt_server_whispercpp')],
      ['openai', t('stt_server_api')],
    ],
    s.stt_server
  )
  const model = h('input', {
    class: FIELD,
    id: 'syn-stt-model',
    value: s.stt_model || '',
    placeholder: 'openai/whisper-large-v3-turbo',
  })
  const quality = select(
    h,
    'syn-stt-quality',
    [
      ['fast', t('quality_fast')],
      ['balanced', t('quality_balanced')],
      ['accurate', t('quality_accurate')],
    ],
    s.stt_quality || 'balanced'
  )
  const words = h('textarea', {
    class: FIELD,
    id: 'syn-stt-words',
    rows: '3',
    maxlength: String(maxWords),
    placeholder: t('stt_words_example'),
  })
  words.value = s.stt_words || ''
  const modelBox = labelled(h, 'syn-stt-model', t('stt_model'), model, t('stt_model_help'))
  const qualityBox = labelled(
    h,
    'syn-stt-quality',
    t('stt_quality'),
    quality,
    t('stt_quality_help')
  )
  const follow = () => {
    const api = server.value === 'openai'
    modelBox.style.display = api ? '' : 'none'
    qualityBox.style.display = api ? 'none' : ''
  }
  server.addEventListener('change', follow)
  follow()
  return {
    nodes: [
      labelled(h, 'syn-stt-server', t('stt_server'), server, t('stt_server_help')),
      modelBox,
      qualityBox,
      labelled(h, 'syn-stt-words', t('stt_words'), words, t('stt_words_help', { max: maxWords })),
    ],
    values: () => ({
      stt_server: server.value,
      stt_model: model.value,
      stt_quality: quality.value,
      stt_words: words.value,
    }),
  }
}

/**
 * The languages meetings offer, found by name, and the default among them.
 * The offered ones come first, so the current choice shows without a search.
 *
 * @param {string[]} codes Whisper's language codes, as Synaplan lists them
 * @param {(code: string) => string} name a language's name in the page's language
 */
export function languagePicker(h, s, t, codes, name) {
  const chosen = new Set(s.languages || [])
  const auto = checkbox(h, `syn-lang-${AUTO}`, name(AUTO), chosen.has(AUTO))
  const find = h('input', {
    class: FIELD,
    id: 'syn-lang-find',
    type: 'search',
    autocomplete: 'off',
    placeholder: t('languages_find'),
    'aria-label': t('languages_find'),
  })
  const byName = [...codes].sort((a, b) => name(a).localeCompare(name(b)))
  const ordered = [...byName.filter((c) => chosen.has(c)), ...byName.filter((c) => !chosen.has(c))]
  const rows = ordered.map((code) => ({
    code,
    label: name(code).toLowerCase(),
    box: checkbox(h, `syn-lang-${code}`, name(code), chosen.has(code)),
  }))
  const list = h(
    'div',
    {
      class:
        'max-h-56 overflow-y-auto grid gap-1 sm:grid-cols-2 p-2 rounded-xl border border-light-border/30 dark:border-dark-border/20',
      role: 'group',
      'aria-label': t('languages'),
    },
    rows.map((row) => row.box.node)
  )
  const summary = h('p', { class: QUIET, role: 'status' })
  const defLang = h('select', { class: FIELD, id: 'syn-def-lang' })
  const picked = () => [
    ...(auto.input.checked ? [AUTO] : []),
    ...rows.filter((row) => row.box.input.checked).map((row) => row.code),
  ]
  const refresh = () => {
    const offered = picked()
    const current = defLang.value || s.default_language
    defLang.innerHTML = ''
    for (const code of offered) {
      const option = h('option', { value: code, text: name(code) })
      if (code === current) option.selected = true
      defLang.appendChild(option)
    }
    summary.className = offered.length ? QUIET : ALERT
    summary.textContent = offered.length
      ? t('languages_offered', { list: offered.map(name).join(', ') })
      : t('languages_none')
  }
  find.addEventListener('input', () => {
    const query = find.value.trim().toLowerCase()
    for (const row of rows) {
      const match = !query || row.label.includes(query) || row.code.startsWith(query)
      row.box.node.style.display = match ? '' : 'none'
    }
  })
  for (const box of [auto, ...rows.map((row) => row.box)])
    box.input.addEventListener('change', refresh)
  refresh()
  return {
    node: h('div', { class: 'grid gap-2' }, [
      h('div', { class: 'txt-primary text-sm font-semibold', text: t('languages') }),
      h('p', { class: QUIET, text: t('languages_help') }),
      auto.node,
      h('p', { class: QUIET, text: t('language_auto_help') }),
      find,
      list,
      summary,
      h('label', { class: QUIET, for: 'syn-def-lang', text: t('default_language') }),
      defLang,
    ]),
    values: () => ({ languages: picked(), default_language: defLang.value }),
  }
}

/** 16-bit mono PCM at RATE, the form every speech server reads. */
function wavBlob(samples) {
  const buffer = new ArrayBuffer(44 + samples.length * 2)
  const view = new DataView(buffer)
  const text = (offset, value) => {
    for (let i = 0; i < value.length; i++) view.setUint8(offset + i, value.charCodeAt(i))
  }
  text(0, 'RIFF')
  view.setUint32(4, 36 + samples.length * 2, true)
  text(8, 'WAVE')
  text(12, 'fmt ')
  view.setUint32(16, 16, true)
  view.setUint16(20, 1, true)
  view.setUint16(22, 1, true)
  view.setUint32(24, RATE, true)
  view.setUint32(28, RATE * 2, true)
  view.setUint16(32, 2, true)
  view.setUint16(34, 16, true)
  text(36, 'data')
  view.setUint32(40, samples.length * 2, true)
  for (let i = 0; i < samples.length; i++) {
    const sample = Math.max(-1, Math.min(1, samples[i]))
    view.setInt16(44 + i * 2, sample < 0 ? sample * 0x8000 : sample * 0x7fff, true)
  }
  return new Blob([buffer], { type: 'audio/wav' })
}

/** Any audio the browser can play, as at most MAX_SECONDS of WAV. */
async function toWav(blob) {
  const bytes = await blob.arrayBuffer()
  const Context = window.AudioContext || window.webkitAudioContext
  const context = new Context()
  let decoded
  try {
    decoded = await context.decodeAudioData(bytes)
  } finally {
    context.close()
  }
  const length = Math.max(1, Math.ceil(Math.min(decoded.duration, MAX_SECONDS) * RATE))
  const offline = new OfflineAudioContext(1, length, RATE)
  const source = offline.createBufferSource()
  source.buffer = decoded
  source.connect(offline.destination)
  source.start()
  return wavBlob((await offline.startRendering()).getChannelData(0))
}

/**
 * "Try it": 10 seconds from the microphone or an audio file, through the
 * speech server with the values on the page, saved or not.
 *
 * @param {() => object} read the page's speech values and the language to try
 */
export function tryCard(h, base, t, read, name) {
  const status = h('p', { class: QUIET, role: 'status' })
  const heard = h('p', {
    class: 'txt-primary text-sm whitespace-pre-wrap',
    'data-testid': 'syn-try-text',
  })
  const file = h('input', { type: 'file', accept: 'audio/*', id: 'syn-try-file', class: 'hidden' })
  const record = h('button', {
    type: 'button',
    class: 'btn-secondary px-4 py-2.5 text-sm font-medium',
    text: t('try_record'),
  })
  const choose = h('button', {
    type: 'button',
    class: 'btn-secondary px-4 py-2.5 text-sm font-medium',
    text: t('try_file'),
  })
  const say = (text, alert = false) => {
    status.className = alert ? ALERT : QUIET
    status.textContent = text
  }

  // Tries can overlap (two files, or two presets compared); only the latest
  // one may write its answer.
  let latest = 0
  async function send(blob) {
    const mine = ++latest
    heard.textContent = ''
    say(t('try_working'))
    let wav
    try {
      wav = await toWav(blob)
    } catch {
      if (mine === latest) say(t('try_unreadable'), true)
      return
    }
    if (mine !== latest) return
    const form = new FormData()
    form.append('audio', wav, 'try.wav')
    for (const [key, value] of Object.entries(read())) form.append(key, value)
    let ok = false
    let data = {}
    try {
      const response = await fetch(`${base}/api/v1/plugins/synascriber/admin/speech/try`, {
        method: 'POST',
        credentials: 'include',
        headers: { Accept: 'application/json' },
        body: form,
      })
      ok = response.ok
      data = await response.json().catch(() => ({}))
    } catch {
      // No answer at all: ok stays false and the generic message shows.
    }
    if (mine !== latest) return
    if (!ok) {
      say(t('try_failed', { message: data.message || t('not_ok') }), true)
      return
    }
    const seconds = (Number(data.ms || 0) / 1000).toFixed(1)
    const parts = [t('try_heard', { seconds })]
    if (data.language) parts.push(t('try_language', { language: name(data.language) }))
    say(parts.join(' · '))
    heard.textContent =
      data.text || (data.dropped === 'hallucination' ? t('try_filtered') : t('try_silence'))
  }

  const card = h('div', { class: 'grid gap-2', 'data-testid': 'syn-try' }, [
    h('div', { class: 'txt-primary text-sm font-semibold', text: t('try_title') }),
    h('p', { class: QUIET, text: t('try_help') }),
    h('div', { class: 'flex flex-wrap items-center gap-3' }, [record, choose, file]),
    status,
    heard,
  ])

  let recorder = null
  // While the browser asks for the microphone, a second click must not
  // open a second one.
  let asking = false
  const stop = () => {
    if (recorder && recorder.state === 'recording') recorder.stop()
  }
  record.addEventListener('click', async () => {
    if (asking) return
    if (recorder) {
      stop()
      return
    }
    asking = true
    record.disabled = true
    let stream
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true })
    } catch {
      say(t('try_mic_denied'), true)
      return
    } finally {
      asking = false
      record.disabled = false
    }
    // The app gives plugin pages no unmount hook: leaving the page or saving
    // takes this card out of the document. Then the microphone goes off and
    // nothing is sent, as there is no Stop button left to see.
    if (!card.isConnected) {
      stream.getTracks().forEach((track) => track.stop())
      return
    }
    const chunks = []
    let discard = false
    recorder = new MediaRecorder(stream)
    recorder.addEventListener('dataavailable', (event) => chunks.push(event.data))
    let left = RECORD_SECONDS
    const tick = setInterval(() => {
      if (!card.isConnected) {
        discard = true
        stop()
        return
      }
      left -= 1
      say(t('try_recording', { seconds: Math.max(left, 0) }))
      if (left <= 0) stop()
    }, 1000)
    recorder.addEventListener(
      'stop',
      () => {
        clearInterval(tick)
        stream.getTracks().forEach((track) => track.stop())
        recorder = null
        record.textContent = t('try_record')
        if (!discard) send(new Blob(chunks, { type: chunks[0]?.type || 'audio/webm' }))
      },
      { once: true }
    )
    recorder.start()
    record.textContent = t('try_stop')
    say(t('try_recording', { seconds: left }))
  })
  choose.addEventListener('click', () => file.click())
  file.addEventListener('change', () => {
    const picked = file.files && file.files[0]
    file.value = ''
    if (picked) send(picked)
  })

  return card
}
