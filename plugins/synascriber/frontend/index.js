// synaScriber plugin page in Synaplan: your meeting notes, and for
// administrators the settings and the connection checks.

let translate = (key) => key
let currentLocale = 'en'
// The transcriber secret typed or generated on this visit. Synaplan never
// shows a stored secret again, so the handoff text keeps it after a save.
let typedSecret = ''

function lang() {
  return currentLocale
}

function t(key, params = {}) {
  return translate(key, params)
}

/** Which introduction and empty state the switches that are on call for. */
function copyKey(flags, which) {
  const jitsi = !!flags.enabled
  const opentalk = !!flags.opentalk
  if (jitsi && opentalk) return which === 'intro' ? 'intro_both' : 'empty_both'
  if (opentalk) return which === 'intro' ? 'intro_opentalk' : 'empty_opentalk'
  if (jitsi) return which === 'intro' ? 'intro' : 'empty'
  return which === 'intro' ? 'intro_off' : 'empty_off'
}
// Whisper says "jw" for Javanese; the browser names it by its ISO code.
const NAME_CODES = { jw: 'jv' }
// Chromium has no names for these two.
const MISSING_NAMES = { ba: 'Bashkir', bo: 'Tibetan' }
let names = null

/** A language's name in the page's language; "auto" has a name of its own. */
function languageName(code) {
  if (code === 'auto') return t('language_auto')
  try {
    if (!names || names.locale !== lang()) {
      names = {
        locale: lang(),
        of: new Intl.DisplayNames([lang(), 'en'], { type: 'language', fallback: 'none' }),
      }
    }
    const name = names.of.of(NAME_CODES[code] || code) || MISSING_NAMES[code]
    return name ? name.charAt(0).toLocaleUpperCase(lang()) + name.slice(1) : code
  } catch {
    return code
  }
}
const FIELD =
  'mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]'

function h(tag, attrs = {}, children = []) {
  const node = document.createElement(tag)
  for (const [key, value] of Object.entries(attrs)) {
    if (key === 'text') node.textContent = value
    else if (key.startsWith('on')) node.addEventListener(key.slice(2), value)
    else node.setAttribute(key, value)
  }
  for (const child of children) if (child) node.appendChild(child)
  return node
}

async function call(base, method, path, body) {
  const response = await fetch(`${base}/api/v1/plugins/synascriber${path}`, {
    method,
    credentials: 'include',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
  })
  const data = await response.json().catch(() => ({}))
  return { ok: response.ok, status: response.status, data }
}

function sessionsCard(list, flags) {
  const card = h('section', { class: 'surface-card rounded-lg p-4' }, [
    h('h2', { class: 'txt-primary text-base font-semibold', text: t('mine') }),
  ])
  if (!list.length) {
    card.appendChild(
      h('p', { class: 'txt-secondary text-sm mt-2', text: t(copyKey(flags, 'empty')) })
    )
    return card
  }
  const ul = h('ul', { class: 'mt-2 divide-y divide-light-border/30 dark:divide-dark-border/20' })
  for (const s of list) {
    const when = s.startedAt ? new Date(s.startedAt).toLocaleString(lang()) : ''
    const row = h('li', { class: 'py-2 flex flex-wrap items-center gap-3' }, [
      h('span', { class: 'txt-primary text-sm font-medium', text: s.room }),
      h('span', {
        class: 'txt-secondary text-sm',
        text: t(s.source === 'opentalk' ? 'source_opentalk' : 'source_jitsi'),
      }),
      h('span', {
        class: 'txt-secondary text-sm',
        text: `${when} · ${languageName(s.language)} · ${s.folder}`,
      }),
      h('span', { class: 'txt-secondary text-sm', text: t(`state_${s.state}`) }),
      s.received
        ? h('span', { class: 'txt-secondary text-sm', text: t('from', { name: s.startedBy }) })
        : null,
    ])
    if (s.fileId)
      row.appendChild(
        h('a', {
          class: 'btn-secondary px-4 py-2.5 rounded-lg text-sm font-medium',
          href: `/files?file=${s.fileId}`,
          text: t('open'),
        })
      )
    ul.appendChild(row)
  }
  card.appendChild(ul)
  card.appendChild(
    h('a', {
      class: 'btn-secondary inline-flex mt-3 px-4 py-2.5 rounded-lg text-sm font-medium',
      href: '/files/generated',
      text: t('all_generated'),
    })
  )
  return card
}

function checkLine(ok, label) {
  return h('p', {
    class: ok ? 'txt-primary text-sm' : 'text-sm text-red-600 dark:text-red-400',
    text: `${ok ? '✓' : '✗'} ${label}: ${ok ? t('ok') : t('not_ok')}`,
  })
}

function secretLine(set, label) {
  return h('p', {
    class: set ? 'txt-secondary text-sm' : 'text-sm text-red-600 dark:text-red-400',
    text: `${label}: ${set ? t('secret_set') : t('secret_missing')}`,
  })
}

function passwordField(id, label) {
  const input = h('input', {
    class: FIELD,
    id,
    type: 'password',
    autocomplete: 'new-password',
    value: '',
  })
  return {
    input,
    node: h('div', {}, [
      h('label', { class: 'txt-secondary text-sm', for: id, text: label }),
      input,
      h('p', { class: 'txt-secondary text-sm', text: t('secret_keep') }),
    ]),
  }
}

function textField(id, label, value, placeholder) {
  const input = h('input', { class: FIELD, id, value, placeholder: placeholder || '' })
  return {
    input,
    node: h('div', {}, [
      h('label', { class: 'txt-secondary text-sm', for: id, text: label }),
      input,
    ]),
  }
}

function checkBox(id, label, checked) {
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

function anchor(id, label) {
  return h('a', { href: `#${id}`, class: 'txt-primary text-sm underline', text: label })
}

function adminCard(base, status, onSaved, kit, speechUi, notice = '') {
  const s = status.settings
  const contacts = status.contacts || {}
  const card = h('section', { class: 'surface-card rounded-lg p-4 grid gap-4' }, [
    h('h2', { class: 'txt-primary text-base font-semibold', text: t('admin') }),
    h('p', { class: 'txt-secondary text-sm', text: t('offer') }),
    h('nav', { class: 'flex flex-wrap gap-x-3 gap-y-1', 'aria-label': t('admin') }, [
      anchor('syn-speech', t('nav_speech')),
      anchor('syn-jitsi', t('nav_jitsi')),
      anchor('syn-opentalk', t('nav_opentalk')),
      anchor('syn-next', t('nav_next')),
    ]),
  ])

  const speech = checkLine(!!status.checks.speech, t('check_speech'))
  const stt = textField('syn-stt', t('stt_url'), s.stt_url, 'http://stt.example:8080')
  const sttFields = speechUi.serverFields(h, s, t, status.speech?.maxWords || 600)
  const transcriberSecret = passwordField('syn-transcriber-secret', t('transcriber_secret'))
  const generatedNote = h('p', { class: 'txt-secondary text-sm', role: 'status' })
  const generate = h('button', {
    type: 'button',
    class: 'btn-secondary px-4 py-2.5 text-sm font-medium',
    text: t('secret_generate'),
    onclick: () => {
      transcriberSecret.input.type = 'text'
      transcriberSecret.input.value = kit.randomSecret()
      transcriberSecret.input.dispatchEvent(new Event('input'))
      generatedNote.textContent = t('secret_generated')
    },
  })
  const share = checkBox('syn-share', t('share'), !!s.share_with_participants)
  const captions = checkBox('syn-captions', t('captions'), s.captions !== false)
  const picker = speechUi.languagePicker(h, s, t, status.speech?.languages || [], languageName)
  const trial = speechUi.tryCard(
    h,
    base,
    t,
    () => ({
      language: picker.values().default_language || 'auto',
      stt_url: stt.input.value,
      ...sttFields.values(),
    }),
    languageName
  )
  const folder = textField('syn-folder', t('default_folder'), s.default_folder, '')
  folder.input.maxLength = 64

  const enabled = checkBox('syn-enabled', t('enabled'), !!s.enabled)
  const jitsi = textField('syn-jitsi-url', t('jitsi_url'), s.jitsi_url, 'https://meet.example.org')
  const prosody = textField('syn-prosody', t('prosody_url'), s.prosody_url, 'http://prosody:5280')
  const prosodySecret = passwordField('syn-prosody-secret', t('secret'))

  const read = () => ({
    synaplanUrl: (base || window.location.origin).replace(/\/+$/, ''),
    secret: transcriberSecret.input.value || typedSecret,
    jitsiUrl: jitsi.input.value.trim().replace(/\/+$/, ''),
    setup: status.setup || {},
  })
  const jitsiHandoff = kit.handoffCard(h, 'jitsi', read, t)
  const opentalkHandoff = kit.handoffCard(h, 'opentalk', read, t)
  const showHandoffs = () => {
    jitsiHandoff.node.style.display = enabled.input.checked ? '' : 'none'
    opentalkHandoff.node.style.display = opentalk.input.checked ? '' : 'none'
  }
  for (const field of [transcriberSecret.input, jitsi.input]) {
    field.addEventListener('input', () => {
      jitsiHandoff.refresh()
      opentalkHandoff.refresh()
    })
  }

  const opentalk = checkBox('syn-opentalk-on', t('opentalk'), !!s.opentalk_enabled)
  enabled.input.addEventListener('change', showHandoffs)
  opentalk.input.addEventListener('change', showHandoffs)
  const opentalkMissing = []
  if (!status.checks.speech) opentalkMissing.push(t('opentalk_missing_speech'))
  if (!status.checks.transcriber) opentalkMissing.push(t('opentalk_missing_secret'))
  const opentalkReady = opentalkMissing.length === 0
  const opentalkStatus = s.opentalk_enabled
    ? h('p', {
        class: opentalkReady ? 'txt-primary text-sm' : 'text-sm text-red-600 dark:text-red-400',
        text: opentalkReady
          ? `✓ ${t('check_opentalk')}: ${t('ok')}`
          : `✗ ${t('check_opentalk')}: ${t('opentalk_missing', { what: opentalkMissing.join('; ') })}`,
      })
    : h('p', { class: 'txt-secondary text-sm', text: t('off') })

  // A save redraws this card, so the new card carries the confirmation.
  const message = h('p', { class: 'txt-primary text-sm', role: 'status', text: notice })
  const form = h('form', { class: 'grid gap-6' }, [
    h('section', { id: 'syn-speech', class: 'grid gap-3' }, [
      h('h3', { class: 'txt-primary text-sm font-semibold', text: t('section_speech') }),
      h('p', { class: 'txt-secondary text-sm', text: t('section_speech_help') }),
      speech,
      stt.node,
      ...sttFields.nodes,
      h('p', {
        class: 'txt-secondary text-sm',
        text: `${t('stt_api_key')}: ${s.stt_api_key ? t('secret_set') : t('secret_none')}`,
      }),
      secretLine(!!s.transcriber_secret, t('transcriber_secret')),
      transcriberSecret.node,
      h('div', { class: 'flex flex-wrap items-center gap-3' }, [generate, generatedNote]),
      picker.node,
      trial,
      folder.node,
      share.node,
      captions.node,
    ]),
    h(
      'section',
      {
        id: 'syn-jitsi',
        class: 'grid gap-3 border-t border-light-border/30 dark:border-dark-border/20 pt-4',
      },
      [
        h('h3', { class: 'txt-primary text-sm font-semibold', text: t('section_jitsi') }),
        h('p', { class: 'txt-secondary text-sm', text: t('section_jitsi_help') }),
        enabled.node,
        s.enabled
          ? checkLine(!!status.checks.jitsi, t('check_jitsi'))
          : h('p', { class: 'txt-secondary text-sm', text: t('off') }),
        jitsi.node,
        prosody.node,
        secretLine(!!s.prosody_secret, t('secret')),
        prosodySecret.node,
        s.enabled ? kit.contactLine(h, contacts.jitsi, t, lang()) : null,
        jitsiHandoff.node,
      ]
    ),
    h(
      'section',
      {
        id: 'syn-opentalk',
        class: 'grid gap-3 border-t border-light-border/30 dark:border-dark-border/20 pt-4',
      },
      [
        h('h3', { class: 'txt-primary text-sm font-semibold', text: t('section_opentalk') }),
        h('p', { class: 'txt-secondary text-sm', text: t('opentalk_hint') }),
        opentalk.node,
        opentalkStatus,
        s.opentalk_enabled ? kit.contactLine(h, contacts.opentalk, t, lang()) : null,
        opentalkHandoff.node,
      ]
    ),
    h(
      'section',
      {
        id: 'syn-next',
        class: 'grid gap-2 border-t border-light-border/30 dark:border-dark-border/20 pt-4',
      },
      [
        h('h3', { class: 'txt-primary text-sm font-semibold', text: t('section_next') }),
        h('p', { class: 'txt-secondary text-sm', text: t('section_next_help') }),
        h('p', { class: 'txt-secondary text-sm', text: `${t('next_talk')}: ${t('next_later')}` }),
        h('p', { class: 'txt-secondary text-sm', text: `${t('next_bbb')}: ${t('next_later')}` }),
      ]
    ),
    h('div', {}, [
      h('button', {
        type: 'submit',
        class: 'btn-primary px-4 py-2.5 text-sm font-medium',
        text: t('save'),
      }),
    ]),
    message,
  ])
  form.addEventListener('submit', async (event) => {
    event.preventDefault()
    const body = {
      enabled: enabled.input.checked,
      share_with_participants: share.input.checked,
      captions: captions.input.checked,
      opentalk_enabled: opentalk.input.checked,
      ...picker.values(),
      ...sttFields.values(),
      default_folder: folder.input.value,
      jitsi_url: jitsi.input.value,
      stt_url: stt.input.value,
      prosody_url: prosody.input.value,
    }
    if (transcriberSecret.input.value !== '')
      body.transcriber_secret = transcriberSecret.input.value
    if (prosodySecret.input.value !== '') body.prosody_secret = prosodySecret.input.value
    const res = await call(base, 'PUT', '/admin/settings', body)
    if (!res.ok) {
      message.className = 'text-sm text-red-600 dark:text-red-400'
      message.textContent = res.data.message || t('error')
      return
    }
    if (body.transcriber_secret) typedSecret = body.transcriber_secret
    onSaved(res.data, t('saved'))
  })
  showHandoffs()
  card.appendChild(form)
  return card
}

/** A module next to this file, at the same version, so a cached copy never mixes in. */
async function loadModule(name) {
  const url = new URL(`./${name}`, import.meta.url)
  url.search = new URL(import.meta.url).search
  return import(url.href)
}

export default {
  async mount(el, ctx) {
    currentLocale = String(ctx.locale || 'en').slice(0, 2)
    translate = (key, params = {}) =>
      typeof ctx.t === 'function' ? ctx.t('page.' + key, params) : key
    const base = ctx.apiBaseUrl || ''
    const intro = h('p', { class: 'txt-secondary text-sm', text: t('intro') })
    const root = h('div', { class: 'max-w-3xl mx-auto p-4 grid gap-4' }, [
      h('h1', { class: 'txt-primary text-xl font-semibold', text: t('title') }),
      intro,
    ])
    el.innerHTML = ''
    el.appendChild(root)

    // The host names the page: 'user' under Apps, 'admin' under Admin. A host
    // that names none gets both, as before.
    const view = ctx.view === 'user' || ctx.view === 'admin' ? ctx.view : 'both'
    const mine = await call(base, 'GET', '/me/sessions')
    if (!mine.ok) {
      root.appendChild(
        h('p', { class: 'text-sm text-red-600 dark:text-red-400', text: t('error') })
      )
      return
    }
    const flags = { enabled: !!mine.data.enabled, opentalk: !!mine.data.opentalk }
    const list = h('div')
    const showList = () => {
      if (view === 'admin') return
      intro.textContent = t(copyKey(flags, 'intro'))
      list.innerHTML = ''
      list.appendChild(sessionsCard(mine.data.sessions || [], flags))
    }
    if (view === 'admin') {
      intro.remove()
    } else {
      showList()
      root.appendChild(list)
    }

    if (mine.data.admin && view === 'user') {
      root.appendChild(
        h('p', { class: 'txt-secondary text-sm' }, [
          document.createTextNode(t('settings_elsewhere') + ' '),
          h('a', {
            href: '/admin/plugins/synascriber',
            class: 'txt-primary text-sm underline',
            text: t('settings_open'),
            // A plain click stays in the app; a modified click keeps the link.
            onclick: (event) => {
              if (typeof ctx.navigate !== 'function' || event.button !== 0) return
              if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
              event.preventDefault()
              ctx.navigate('/admin/plugins/synascriber')
            },
          }),
        ])
      )
    }

    if (mine.data.admin && view !== 'user') {
      const [status, kit, speechUi] = await Promise.all([
        call(base, 'GET', '/admin/status'),
        loadModule('setup.js'),
        loadModule('speech.js'),
      ])
      if (status.ok) {
        const slot = h('div')
        const draw = (data, notice = '') => {
          const settings = data.settings || {}
          flags.enabled = !!settings.enabled
          flags.opentalk = !!settings.opentalk_enabled
          showList()
          slot.innerHTML = ''
          slot.appendChild(adminCard(base, data, draw, kit, speechUi, notice))
        }
        draw(status.data)
        root.appendChild(slot)
      }
    }
  },
}
