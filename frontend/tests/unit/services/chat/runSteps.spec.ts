import { describe, expect, it } from 'vitest'
import de from '@/i18n/locales/de/chat.json'
import en from '@/i18n/locales/en/chat.json'
import es from '@/i18n/locales/es/chat.json'
import fr from '@/i18n/locales/fr/chat.json'
import tr from '@/i18n/locales/tr/chat.json'
import {
  addStep,
  toolActivity,
  answerWithoutSaid,
  groupVerbKey,
  runRows,
  stepDuration,
  stepFrom,
  toolCounts,
  toolResultText,
  toolSubject,
  toolVerbKey,
  type RunStep,
  type RunToolStep,
} from '@/services/chat/run/runSteps'

function tool(seq: number, name: string, args = '{}'): RunToolStep {
  return stepFrom(seq, 'tool.result', { tool: name, args, result: 'ok' }) as RunToolStep
}

function declined(seq: number, name: string): RunToolStep {
  return stepFrom(seq, 'tool.result', { tool: name, declined: true }) as RunToolStep
}

describe('run steps from events', () => {
  it('reads a tool call with what went in and what came back', () => {
    expect(
      stepFrom(7, 'tool.result', {
        tool: 'crm_find',
        title: 'Find a contact',
        source: 'mcp',
        args: '{"name": "Ada"}',
        result: 'Ada Lovelace',
        truncated: true,
        failed: false,
        ms: 1219,
        chars: 9000,
      })
    ).toEqual({
      kind: 'tool',
      seq: 7,
      tool: 'crm_find',
      title: 'Find a contact',
      source: 'mcp',
      args: '{"name": "Ada"}',
      result: 'Ada Lovelace',
      truncated: true,
      failed: false,
      unknown: false,
      declined: false,
      note: '',
      ms: 1219,
      chars: 9000,
    })
  })

  it('takes nothing on trust from an event', () => {
    expect(stepFrom(1, 'tool.result', { tool: '', args: '{}' })).toBeNull()
    expect(stepFrom(1, 'tool.result', { tool: 'web_search', args: 5, ms: 'soon' })).toMatchObject({
      args: '',
      result: '',
      ms: 0,
      failed: false,
      title: null,
    })
    expect(stepFrom(1, 'said', { text: '   ' })).toBeNull()
    expect(stepFrom(1, 'plan.updated', {})).toBeNull()
    expect(stepFrom(1, 'text.delta', { text: 'hello' })).toBeNull()
    expect(stepFrom(1, 'run.ended', { status: 'completed' })).toBeNull()
  })

  it('drops a thought that was short and left nothing to read', () => {
    expect(stepFrom(1, 'thought', { ms: 400, text: '' })).toBeNull()
    expect(stepFrom(1, 'thought', { ms: 400, text: 'Check the date.' })).toMatchObject({
      kind: 'thought',
      text: 'Check the date.',
    })
    expect(stepFrom(1, 'thought', { step: 3, ms: 4200, text: '' })).toMatchObject({
      kind: 'thought',
      step: 3,
      ms: 4200,
    })
  })

  it('keeps the steps in the order they happened and each one once', () => {
    const steps: RunStep[] = []
    addStep(steps, tool(7, 'web_fetch'))
    addStep(steps, { kind: 'said', seq: 3, text: 'I will look.' })
    addStep(steps, tool(7, 'web_fetch'))
    addStep(steps, { kind: 'summarized', seq: 5 })

    expect(steps.map((step) => step.seq)).toEqual([3, 5, 7])
  })

  it('takes the plan away when the run dropped it, however often the log is read', () => {
    const steps: RunStep[] = []
    const events: [number, Record<string, unknown>][] = [
      [2, { items: [{ text: 'Search', state: 'in_progress' }] }],
      [6, { items: [] }],
    ]
    for (const [seq, data] of [...events, ...events]) {
      const step = stepFrom(seq, 'plan.updated', data)
      if (step !== null) addStep(steps, step)
    }

    expect(steps).toEqual([])
  })

  it('shows one plan, as the run last wrote it, where it first appeared', () => {
    const steps: RunStep[] = []
    addStep(steps, { kind: 'plan', seq: 2, items: [{ text: 'Search', state: 'in_progress' }] })
    addStep(steps, tool(4, 'web_search'))
    addStep(steps, { kind: 'plan', seq: 6, items: [{ text: 'Search', state: 'done' }] })

    expect(steps).toHaveLength(2)
    expect(steps[0]).toEqual({ kind: 'plan', seq: 2, items: [{ text: 'Search', state: 'done' }] })
  })
})

describe('run step rows', () => {
  it('folds tool calls in a row into one line and leaves a single one alone', () => {
    const rows = runRows([
      { kind: 'thought', seq: 1, step: 1, ms: 4000, text: '' },
      tool(2, 'web_search'),
      tool(3, 'web_fetch'),
      { kind: 'said', seq: 4, text: 'Now the file.' },
      tool(5, 'read_document'),
    ])

    expect(rows.map((row) => row.kind)).toEqual(['step', 'group', 'step', 'step'])
    expect(rows[1].kind === 'group' && rows[1].tools.map((step) => step.seq)).toEqual([2, 3])
  })

  it('counts a group by what the tools did', () => {
    expect(
      toolCounts([
        tool(1, 'web_search'),
        tool(2, 'knowledge_search'),
        tool(3, 'web_fetch'),
        tool(4, 'mcp__crm__find'),
      ])
    ).toEqual([
      { kind: 'search', count: 2 },
      { kind: 'page', count: 1 },
      { kind: 'app', count: 1 },
    ])
  })

  it('names the tools it knows and calls every other one a tool', () => {
    expect(toolVerbKey(tool(1, 'web_search'))).toBe('did.web_search')
    expect(toolVerbKey(tool(1, 'query_table'))).toBe('did.query_table')
    expect(toolVerbKey(tool(1, 'mcp__crm__delete_everything'))).toBe('did.tool')
  })

  it('says that a declined call did not happen, whatever tool it was', () => {
    expect(declined(1, 'send_mail')).toMatchObject({ declined: true, failed: false })
    expect(toolVerbKey(declined(1, 'send_mail'))).toBe('notDone.send_mail')
    expect(toolVerbKey(declined(1, 'mcp__crm__delete_everything'))).toBe('notDone.tool')
  })

  it('reads what the person wrote when they declined a call', () => {
    const data = { tool: 'send_mail', declined: true, note: 'Tomorrow, please.' }
    expect(stepFrom(1, 'tool.result', data)).toMatchObject({ note: 'Tomorrow, please.' })
    expect(stepFrom(1, 'tool.result', { ...data, note: 7 })).toMatchObject({ note: '' })
  })

  it('has the words for a declined call in every language', () => {
    const named = Object.keys(en.chat.run.did).filter(
      (name) => toolVerbKey(declined(1, name)) === `notDone.${name}`
    )
    expect(named).toContain('send_mail')
    for (const { chat } of [en, de, es, fr, tr]) {
      const did: Record<string, string> = chat.run.did
      const notDone: Record<string, string> = chat.run.notDone
      expect(Object.keys(notDone).sort()).toEqual([...named].sort())
      for (const name of named) expect(notDone[name]).not.toBe(did[name])
    }
  })

  it('leaves declined calls out of what a group did', () => {
    expect(toolCounts([tool(1, 'web_search'), declined(2, 'send_mail')])).toEqual([
      { kind: 'search', count: 1 },
    ])
    expect(groupVerbKey([tool(1, 'web_search'), declined(2, 'send_mail')])).toBe('explored')
    expect(groupVerbKey([tool(1, 'send_mail'), declined(2, 'send_mail')])).toBe('worked')
    expect(toolCounts([declined(1, 'send_mail'), declined(2, 'share_link')])).toEqual([])
    expect(groupVerbKey([declined(1, 'send_mail'), declined(2, 'share_link')])).toBeNull()
  })

  it('names what a run made or sent and never shows a raw tool name for it', () => {
    for (const name of [
      'create_image',
      'export_pdf',
      'wait_for_media',
      'run_code',
      'share_link',
      'add_to_knowledge',
      'project_plan',
      'connected_tools',
    ]) {
      expect(toolVerbKey(tool(1, name))).toBe(`did.${name}`)
    }
    const made = { ...tool(1, 'create_document'), title: 'Offer.docx' }
    expect(toolSubject(made)).toBe('Offer.docx')
    expect(toolSubject({ ...tool(2, 'run_code'), title: 'Run code' })).toBe('')
    expect(toolSubject({ ...tool(3, 'wait_for_media', '{"query": "x"}') })).toBe('')
    expect(toolSubject({ ...tool(4, 'mcp__wiki__ask'), title: 'Ask the wiki' })).toBe(
      'Ask the wiki'
    )
    expect(toolSubject(tool(5, 'mcp__wiki__ask'))).toBe('mcp__wiki__ask')
  })

  it('says a group explored only when every call looked something up', () => {
    expect(groupVerbKey([tool(1, 'web_search'), tool(2, 'read_document')])).toBe('explored')
    expect(groupVerbKey([tool(1, 'web_search'), tool(2, 'create_image')])).toBe('worked')
    expect(groupVerbKey([tool(1, 'web_search'), tool(2, 'mcp__crm__find')])).toBe('worked')
    expect(
      toolCounts([tool(1, 'create_image'), tool(2, 'export_pdf'), tool(3, 'share_link')])
    ).toEqual([
      { kind: 'made', count: 2 },
      { kind: 'app', count: 1 },
    ])
  })

  it('counts a computed table apart from the files it read', () => {
    expect(
      toolCounts([
        tool(1, 'query_table', '{}'),
        tool(2, 'query_table', '{}'),
        tool(3, 'read_document', '{}'),
      ])
    ).toEqual([
      { kind: 'file', count: 1 },
      { kind: 'table', count: 2 },
    ])
  })

  it('says what a table question asked', () => {
    const asked = JSON.stringify({
      file_id: 15,
      filters: [
        { column: 'Status', op: '=', value: 'aktiv' },
        { column: 'Kundennummer', op: '>', value: '0900' },
        { column: 'Bio', op: 'not_empty' },
      ],
      measure: 'sum',
      column: 'Umsatz',
      group_by: ['Status', 'Bio'],
    })
    expect(toolSubject(tool(1, 'query_table', asked))).toBe(
      'Status = aktiv · Kundennummer > 0900 · Bio not_empty · sum(Umsatz) · Status / Bio'
    )
    expect(toolSubject(tool(1, 'query_table', '{"file_id": 15, "filters": "Status"}'))).toBe('')
    const top = JSON.stringify({
      file_id: 15,
      group_by: ['Datum'],
      date_part: 'day',
      order: 'desc',
      limit: 1,
    })
    expect(toolSubject(tool(1, 'query_table', top))).toBe('Datum (day) · ↓1')
    const fewest = JSON.stringify({
      file_id: 15,
      group_by: ['Kunde'],
      measure: 'count_distinct',
      column: 'Datum',
      order: 'asc',
    })
    expect(toolSubject(tool(1, 'query_table', fewest))).toBe('count_distinct(Datum) · Kunde · ↑')
  })

  it('says the words of a table question in the language it is given', () => {
    const words = (key: string, named: Record<string, string>) =>
      `${key}[${Object.values(named).join('|')}]`
    const asked = JSON.stringify({
      filters: [
        { column: 'Notiz', op: 'contains', value: 'Nuss' },
        { column: 'Bio', op: 'not_empty' },
        { column: 'Umsatz', op: '>=', value: '100' },
        { column: 'Status', op: '!=', value: 'aktiv' },
      ],
      measure: 'sum',
      column: 'Umsatz',
      group_by: ['Datum'],
      date_part: 'month',
    })
    expect(toolSubject(tool(1, 'query_table', asked), words)).toBe(
      'contains[Notiz|Nuss] · not_empty[Bio|] · Umsatz ≥ 100 · Status ≠ aktiv · sum[Umsatz] · month[Datum]'
    )
    const madeUp = JSON.stringify({
      measure: 'mode',
      column: 'Umsatz',
      group_by: ['Datum'],
      date_part: 'decade',
    })
    expect(toolSubject(tool(1, 'query_table', madeUp), words)).toBe('mode(Umsatz) · Datum (decade)')
  })

  it('reads what a call was about from its arguments', () => {
    expect(toolSubject(tool(1, 'web_search', '{"query": " php version "}'))).toBe('php version')
    expect(toolSubject(tool(1, 'web_fetch', '{"url": "https://example.com"}'))).toBe(
      'https://example.com'
    )
    expect(toolSubject(tool(1, 'web_fetch', '{"depth": 2}'))).toBe('')
    expect(toolSubject(tool(1, 'web_fetch', '{"url": "https://exa…'))).toBe('')
  })

  it('says a duration the way a person would', () => {
    expect(stepDuration(300)).toEqual({ unit: 'short', value: 0, seconds: 0 })
    expect(stepDuration(4200)).toEqual({ unit: 'seconds', value: 4, seconds: 4 })
    expect(stepDuration(66_000)).toEqual({ unit: 'minutes', value: 1, seconds: 6 })
    expect(stepDuration(120_000)).toEqual({ unit: 'minutes', value: 2, seconds: 0 })
  })
})

describe('the answer without what the run said between steps', () => {
  const said: RunStep[] = [
    { kind: 'said', seq: 2, text: 'I will search for it.' },
    { kind: 'thought', seq: 3, step: 1, ms: 2000, text: '' },
    { kind: 'said', seq: 5, text: 'Now I read the page.' },
  ]

  it('takes the sentences off the start', () => {
    expect(
      answerWithoutSaid(
        'I will search for it.\n\nNow I read the page.\n\nPHP 8.6 is current.',
        said
      )
    ).toBe('PHP 8.6 is current.')
  })

  it('takes only the sentences that are there', () => {
    expect(answerWithoutSaid('Now I read the page.\n\nPHP 8.6 is current.', said)).toBe(
      'PHP 8.6 is current.'
    )
    expect(answerWithoutSaid('I will search for it.\n\nPHP 8.6 is current.', said)).toBe(
      'PHP 8.6 is current.'
    )
    expect(answerWithoutSaid('PHP 8.6 is current.', said)).toBe('PHP 8.6 is current.')
  })
})

describe('the result of a refused tool call', () => {
  const refused = (result: string, failed = true): RunToolStep => ({
    ...tool(1, 'create-pages'),
    failed,
    result,
  })

  it.each([['/skills'], ['/apps/notion?tab=permissions'], ['/apps/mcp?server=17&tab=permissions']])(
    'takes the link to %s off the end',
    (to) => {
      expect(toolResultText(refused(`Das ist blockiert. [Berechtigung ändern](${to})`))).toEqual({
        text: 'Das ist blockiert.',
        link: { label: 'Berechtigung ändern', to },
      })
    }
  )

  it.each([
    ['an address outside the app', 'Failed. [Fix it](https://example.com)'],
    ['another host without a scheme', 'Failed. [Fix it](//example.com/skills)'],
    ['another page of the app', 'Failed. [Fix it](/logout)'],
    ['a link that is not the end', 'See [Skills](/skills) for more.'],
  ])('leaves %s as the text the tool sent', (_, result) => {
    expect(toolResultText(refused(result))).toEqual({ text: result, link: null })
  })

  it('leaves the result of a call that worked alone', () => {
    const page = 'Read this. [Open Skills](/skills)'
    expect(toolResultText(refused(page, false))).toEqual({ text: page, link: null })
  })
})

describe('tool activity', () => {
  it('says in a word what a running tool does, and something general for any other', () => {
    expect(toolActivity('web_search')).toBe('search')
    expect(toolActivity('read_document')).toBe('read')
    expect(toolActivity('create_video')).toBe('media')
    expect(toolActivity('create_document')).toBe('make')
    expect(toolActivity('send_mail')).toBe('send')
    expect(toolActivity('run_code')).toBe('code')
    expect(toolActivity('mcp__1__ask_wiki_question')).toBe('tool')
  })
})
