// What Synaplan's administrator hands to the administrator of a Jitsi or an
// OpenTalk: one text with the guide, the kit, and the values the kit takes,
// plus when that side's subtitles service last reported in.

const REPO = 'https://github.com/metadist/synaplan'
const IMAGE = 'ghcr.io/metadist/synaplan-transcriber'
const GUIDES = {
  jitsi: 'docs/OPENDESK_MEETING_NOTES.md#your-own-jitsi',
  opentalk: 'docs/OPENTALK_MEETING_NOTES.md',
}

const TEXT_FIELD =
  'mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm font-mono focus:outline-none focus:ring-2 focus:ring-[var(--brand)]'

/** A secret like the kits make: 24 random bytes as hex. */
export function randomSecret() {
  const bytes = new Uint8Array(24)
  crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

/** Where the kit of this Synaplan's release is, or of main for a development build. */
function kitSource(release) {
  if (release) {
    return {
      guide: `${REPO}/blob/v${release}`,
      kit: `curl -fsSL ${REPO}/archive/refs/tags/v${release}.tar.gz | tar -xz --strip-components=2 synaplan-${release}/sidecars/synaplan-transcriber`,
    }
  }
  return {
    guide: `${REPO}/blob/main`,
    kit: `curl -fsSL ${REPO}/archive/refs/heads/main.tar.gz | tar -xz --strip-components=2 synaplan-main/sidecars/synaplan-transcriber`,
  }
}

/**
 * The text for the other administrator.
 *
 * @param {'jitsi'|'opentalk'} app
 * @param {{synaplanUrl: string, secret: string, jitsiUrl: string, setup: {issuer?: string, audience?: string, release?: string|null}}} values
 * @param {(key: string, params?: object) => string} t
 */
export function handoffText(app, values, t) {
  const { synaplanUrl, secret, jitsiUrl, setup } = values
  const source = kitSource(setup.release)
  const placeholder = (label) => `<${label}>`
  const lines = [
    t(app === 'jitsi' ? 'handoff_title_jitsi' : 'handoff_title_opentalk'),
    t('handoff_save'),
    '',
    `${t('handoff_guide')}: ${source.guide}/${GUIDES[app]}`,
    `${t('handoff_kit')}:`,
    `  ${source.kit}`,
    '',
    `${t('handoff_values')}:`,
    `SYNAPLAN_URL=${synaplanUrl}`,
    `SYNAPLAN_TRANSCRIBER_SECRET=${secret || placeholder(t('transcriber_secret'))}`,
  ]
  if (app === 'jitsi') {
    lines.push(
      `SYNAPLAN_OIDC_ISSUER=${setup.issuer || placeholder(t('handoff_issuer'))}`,
      'SYNAPLAN_OIDC_CLIENT_ID=synascriber'
    )
  }
  if (setup.release) {
    lines.push(`SYNAPLAN_TRANSCRIBER_IMAGE=${IMAGE}:${setup.release}`)
  }
  lines.push('')
  if (app === 'jitsi') {
    lines.push(
      `${t('handoff_sign_in', { id: 'synascriber' })}:`,
      `  ${t('handoff_redirect')}: ${synaplanUrl}/api/v1/plugins/synascriber/jitsi/silent`,
      `  ${t('handoff_origin')}: ${jitsiUrl || placeholder(t('handoff_jitsi_address'))}`,
      `  ${t('handoff_audience')}: ${setup.audience || placeholder(t('handoff_audience_value'))}`,
      '',
      t('handoff_back_jitsi')
    )
  } else {
    lines.push(t('handoff_back_opentalk'))
  }
  return lines.join('\n')
}

/** When the subtitles service for this meeting app last reported in. */
export function contactLine(h, at, t, locale) {
  if (!at) {
    return h('p', { class: 'txt-secondary text-sm', text: t('contact_none') })
  }
  const when = new Date(at).toLocaleString(locale)
  return h('p', { class: 'txt-primary text-sm', text: `✓ ${t('contact_seen', { time: when })}` })
}

/**
 * The handoff card: the text, kept current while the administrator types,
 * and a copy button.
 *
 * @param {Function} h the page's element helper
 * @param {'jitsi'|'opentalk'} app
 * @param {() => object} read the current values for handoffText
 */
export function handoffCard(h, app, read, t) {
  const id = `syn-handoff-${app}`
  const text = h('textarea', {
    id,
    class: TEXT_FIELD,
    rows: '14',
    readonly: 'readonly',
    spellcheck: 'false',
  })
  const status = h('p', { class: 'txt-secondary text-sm', role: 'status' })
  const refresh = () => {
    text.value = handoffText(app, read(), t)
  }
  const copy = h('button', {
    type: 'button',
    class: 'btn-secondary px-4 py-2.5 text-sm font-medium',
    text: t('handoff_copy'),
    onclick: async () => {
      refresh()
      try {
        await navigator.clipboard.writeText(text.value)
        status.textContent = t('handoff_copied')
      } catch {
        text.focus()
        text.select()
        status.textContent = t('handoff_copy_failed')
      }
    },
  })
  refresh()
  const node = h('div', { class: 'grid gap-2', 'data-testid': id }, [
    h('label', {
      class: 'txt-primary text-sm font-semibold',
      for: id,
      text: t(app === 'jitsi' ? 'handoff_jitsi' : 'handoff_opentalk'),
    }),
    h('p', {
      class: 'txt-secondary text-sm',
      text: t(app === 'jitsi' ? 'handoff_help_jitsi' : 'handoff_help_opentalk'),
    }),
    text,
    h('div', { class: 'flex flex-wrap items-center gap-3' }, [copy, status]),
  ])
  return { node, refresh }
}
