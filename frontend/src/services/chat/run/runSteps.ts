/**
 * The steps a chat run keeps in the chat: what it thought, said and called.
 * They arrive as events while the run works and from the run's kept steps
 * afterwards; both go through {@link stepFrom}, so the list reads the same.
 */
import type { RunPlanItem } from './runCard'
import { planFrom } from './runCard'

export interface RunThoughtStep {
  kind: 'thought'
  seq: number
  /** Which model call of the run thought this; the first is the one that started the run. */
  step: number
  ms: number
  text: string
}

export interface RunSaidStep {
  kind: 'said'
  seq: number
  text: string
}

export interface RunToolStep {
  kind: 'tool'
  seq: number
  tool: string
  /** The tool's own title, for a connected app or an own tool. */
  title: string | null
  source: string | null
  args: string
  result: string
  truncated: boolean
  failed: boolean
  /** The work broke off in the call: it may have run. Such a call counts as failed too. */
  unknown: boolean
  /** The person did not approve the call, or its approval ran out: it did not run. */
  declined: boolean
  /** What the person wrote when they declined the call. */
  note: string
  ms: number
  chars: number
}

export interface RunPlanStep {
  kind: 'plan'
  seq: number
  items: RunPlanItem[]
}

/** The run folded its notes: earlier steps were summarized. */
export interface RunSummarizedStep {
  kind: 'summarized'
  seq: number
}

/**
 * The run asked its person and got these answers; a null answer was left to
 * the run. With `byMessage` the person wrote a chat message instead of using
 * the card, so no question has an answer of its own.
 */
export interface RunAskedStep {
  kind: 'asked'
  seq: number
  byMessage: boolean
  answers: { question: string; answer: string | null }[]
}

export type RunStep =
  RunThoughtStep | RunSaidStep | RunToolStep | RunPlanStep | RunSummarizedStep | RunAskedStep

/** Every model call waits about a second for its first word. A thought shorter than this, with nothing to read, is that wait and not worth a line. */
const SHORT_THOUGHT_MS = 2000

const text = (value: unknown): string => (typeof value === 'string' ? value : '')
const count = (value: unknown): number =>
  typeof value === 'number' && Number.isFinite(value) ? Math.max(0, value) : 0

/** The step one event stands for, or null when the list does not show it. */
export function stepFrom(
  seq: number,
  event: string,
  data: Record<string, unknown>
): RunStep | null {
  switch (event) {
    case 'thought': {
      const ms = count(data.ms)
      const thought = text(data.text).trim()
      if (thought === '' && ms < SHORT_THOUGHT_MS) return null
      return { kind: 'thought', seq, step: count(data.step), ms, text: thought }
    }
    case 'said': {
      const said = text(data.text).trim()
      return said === '' ? null : { kind: 'said', seq, text: said }
    }
    case 'tool.result': {
      const tool = text(data.tool)
      if (tool === '') return null
      return {
        kind: 'tool',
        seq,
        tool,
        title: text(data.title) || null,
        source: text(data.source) || null,
        args: text(data.args),
        result: text(data.result),
        truncated: data.truncated === true,
        failed: data.failed === true,
        unknown: data.unknown === true,
        declined: data.declined === true,
        note: text(data.note),
        ms: count(data.ms),
        chars: count(data.chars),
      }
    }
    case 'plan.updated': {
      const items = planFrom(data.items)
      return items === null ? null : { kind: 'plan', seq, items }
    }
    case 'notes.compacted':
      return { kind: 'summarized', seq }
    case 'run.resumed': {
      if (data.reason !== 'question' || !Array.isArray(data.answers)) return null
      const answers = data.answers.flatMap((pair: unknown) => {
        if (typeof pair !== 'object' || pair === null) return []
        const { question, answer } = pair as Record<string, unknown>
        return typeof question === 'string'
          ? [{ question, answer: typeof answer === 'string' ? answer : null }]
          : []
      })
      return answers.length === 0
        ? null
        : { kind: 'asked', seq, byMessage: data.by === 'message', answers }
    }
    default:
      return null
  }
}

/**
 * Adds a step in the order it happened. The same step read twice (from the
 * stream and from the log) stays once. A run has one plan: a later one takes
 * the place of the earlier, and an empty one takes it away.
 */
export function addStep(steps: RunStep[], step: RunStep): void {
  if (steps.some((known) => known.seq === step.seq)) return
  if (step.kind === 'plan') {
    const at = steps.findIndex((known) => known.kind === 'plan')
    if (at >= 0) {
      if (steps[at].seq < step.seq) {
        if (step.items.length === 0) steps.splice(at, 1)
        else steps[at] = { ...step, seq: steps[at].seq }
      }
      return
    }
    if (step.items.length === 0) return
  }
  const after = steps.findIndex((known) => known.seq > step.seq)
  if (after < 0) steps.push(step)
  else steps.splice(after, 0, step)
}

export type RunRow =
  | { kind: 'step'; key: string; step: RunStep }
  | { kind: 'group'; key: string; tools: RunToolStep[] }

/** The rows of the list: two or more tool calls in a row fold into one line. */
export function runRows(steps: RunStep[]): RunRow[] {
  const rows: RunRow[] = []
  let run: RunToolStep[] = []
  const flush = (): void => {
    if (run.length === 1) rows.push({ kind: 'step', key: `s${run[0].seq}`, step: run[0] })
    else if (run.length > 1) rows.push({ kind: 'group', key: `g${run[0].seq}`, tools: run })
    run = []
  }
  for (const step of steps) {
    if (step.kind === 'tool') {
      run.push(step)
      continue
    }
    flush()
    rows.push({ kind: 'step', key: `s${step.seq}`, step })
  }
  flush()
  return rows
}

/** What a group of tool calls did, counted by kind: searches, pages, files, made files, other tools. */
export type ToolKind = 'search' | 'page' | 'file' | 'table' | 'made' | 'app'

const KINDS: Readonly<Record<string, ToolKind>> = {
  web_search: 'search',
  knowledge_search: 'search',
  conversation_search: 'search',
  project_notes: 'search',
  search_mail: 'search',
  tool_search: 'search',
  connected_tools: 'search',
  web_fetch: 'page',
  read_document: 'file',
  list_files: 'file',
  analyze_image: 'file',
  fetch_from_folder: 'file',
  query_table: 'table',
  create_image: 'made',
  create_video: 'made',
  create_speech: 'made',
  create_document: 'made',
  edit_document: 'made',
  export_pdf: 'made',
  combine_pdf: 'made',
}

/** Kinds that only look things up: a group of only these "explored". */
const LOOKUPS: ReadonlySet<ToolKind> = new Set(['search', 'page', 'file', 'table'])

export function toolKind(tool: string): ToolKind {
  return KINDS[tool] ?? 'app'
}

export function toolCounts(tools: RunToolStep[]): { kind: ToolKind; count: number }[] {
  const order: ToolKind[] = ['search', 'page', 'file', 'table', 'made', 'app']
  return order
    .map((kind) => ({
      kind,
      // A file that was not made is no new file: the failed calls are counted apart. So are
      // the declined ones, of every kind: they did nothing.
      count: tools.filter(
        (tool) =>
          toolKind(tool.tool) === kind && !tool.declined && !(kind === 'made' && tool.failed)
      ).length,
    }))
    .filter((entry) => entry.count > 0)
}

/**
 * "explored" for a group that only looked things up, "worked" for one that
 * also made or sent something, null when every call was declined.
 */
export function groupVerbKey(tools: RunToolStep[]): 'explored' | 'worked' | null {
  const ran = tools.filter((tool) => !tool.declined)
  if (ran.length === 0) return null
  return ran.every((tool) => LOOKUPS.has(toolKind(tool.tool))) ? 'explored' : 'worked'
}

/**
 * The tools the list names in words, under `chat.run.did`. Any other tool,
 * such as one of a connected app, is "Ran" followed by its title or name.
 */
const NAMED: ReadonlySet<string> = new Set([
  'web_search',
  'web_fetch',
  'knowledge_search',
  'read_document',
  'list_files',
  'query_table',
  'conversation_search',
  'project_notes',
  'tool_search',
  'search_mail',
  'create_image',
  'create_video',
  'create_speech',
  'create_document',
  'edit_document',
  'export_pdf',
  'combine_pdf',
  'wait_for_media',
  'run_code',
  'code_execution',
  'analyze_image',
  'add_to_knowledge',
  'project_plan',
  'add_to_calendar',
  'share_link',
  'send_mail',
  'save_to_folder',
  'fetch_from_folder',
  'save_to_notion',
  'send_to_platform',
  'connected_tools',
])

/** Named tools whose title says what they made: the file's name. A call that failed has none. */
const TITLED: ReadonlySet<string> = new Set([
  'create_image',
  'create_video',
  'create_speech',
  'create_document',
  'edit_document',
  'export_pdf',
  'combine_pdf',
])

/** Named tools that look something up: their arguments say what. */
const ASKED: ReadonlySet<string> = new Set([
  'web_search',
  'web_fetch',
  'knowledge_search',
  'read_document',
  'list_files',
  'query_table',
  'conversation_search',
  'project_notes',
  'tool_search',
  'search_mail',
])

/** The tools that wait for an approval and are named in words when it was declined, under `chat.run.notDone`. */
const NOT_DONE: ReadonlySet<string> = new Set([
  'web_search',
  'web_fetch',
  'send_mail',
  'share_link',
  'save_to_folder',
  'save_to_notion',
  'send_to_platform',
  'add_to_calendar',
  'add_to_knowledge',
  'run_code',
])

/** The words for a call, a key under `chat.run`: what it did, or that it did not happen when it was declined. */
export function toolVerbKey(step: Pick<RunToolStep, 'tool' | 'declined'>): string {
  if (step.declined) return `notDone.${NOT_DONE.has(step.tool) ? step.tool : 'tool'}`
  return `did.${NAMED.has(step.tool) ? step.tool : 'tool'}`
}

/**
 * Says a part of a table question in the person's language, from a key under
 * `chat.run.table`: an operator written as a word, a measure, a part of a date.
 */
export type TableWords = (key: string, named: Record<string, string>) => string

/** The one thing a tool call was about, read from its arguments: a query, an address, a file. */
export function toolSubject(step: RunToolStep, words?: TableWords): string {
  if (!NAMED.has(step.tool)) return step.title ?? step.tool
  if (TITLED.has(step.tool)) return step.title ?? ''
  if (!ASKED.has(step.tool)) return ''
  let args: unknown
  try {
    args = JSON.parse(step.args)
  } catch {
    return ''
  }
  if (typeof args !== 'object' || args === null) return ''
  const fields = args as Record<string, unknown>
  if (step.tool === 'query_table') return tableQuestion(fields, words)
  for (const key of ['query', 'q', 'url', 'name', 'file', 'path', 'title']) {
    const value = fields[key]
    if (typeof value === 'string' && value.trim() !== '') return value.trim()
  }
  return ''
}

/**
 * The link a refusal ends with: to the permissions of a connection or to the
 * skills. Only these app pages count. Any other link in a result is text a
 * tool sent, and stays text.
 */
const REFUSAL_LINK =
  /\s\[([^[\]\n]+)\]\((\/skills|\/apps\/notion\?tab=permissions|\/apps\/mcp\?server=\d+&tab=permissions)\)$/

export interface RefusalLinkTarget {
  label: string
  to: string
}

export interface ToolResultText {
  text: string
  link: RefusalLinkTarget | null
}

/** The text of a refused call or step, with the link our own refusals end with taken off its end. */
export function refusalText(text: string): ToolResultText {
  const match = REFUSAL_LINK.exec(text)
  return match === null
    ? { text, link: null }
    : { text: text.slice(0, match.index), link: { label: match[1], to: match[2] } }
}

/** What a tool call gave back, with the link of a refusal taken off its end. */
export function toolResultText(step: RunToolStep): ToolResultText {
  return step.failed ? refusalText(step.result) : { text: step.result, link: null }
}

const SIGNS: Readonly<Record<string, string>> = { '!=': '≠', '<=': '≤', '>=': '≥' }
const WORD_OPS: ReadonlySet<string> = new Set(['contains', 'empty', 'not_empty'])
const MEASURES: ReadonlySet<string> = new Set([
  'count_distinct',
  'sum',
  'avg',
  'median',
  'min',
  'max',
])
const DATE_PARTS: ReadonlySet<string> = new Set([
  'day',
  'week',
  'month',
  'quarter',
  'year',
  'weekday',
])

/**
 * What a table question asked: its filters, its measure, its groups and how
 * many of the top ones. With `words` the parts are said in the person's
 * language; without, and for a part the run made up, as the run sent them.
 */
function tableQuestion(fields: Record<string, unknown>, words?: TableWords): string {
  const text = (value: unknown): string =>
    typeof value === 'string' || typeof value === 'number' ? String(value).trim() : ''
  const filters = Array.isArray(fields.filters) ? fields.filters : []
  const parts = filters
    .map((filter: unknown) => {
      if (typeof filter !== 'object' || filter === null) return ''
      const { column, op, value } = filter as Record<string, unknown>
      if (words && WORD_OPS.has(text(op)) && text(column) !== '') {
        return words(text(op), { column: text(column), value: text(value) })
      }
      return [text(column), SIGNS[text(op)] ?? text(op), text(value)]
        .filter((part) => part !== '')
        .join(' ')
    })
    .filter((part) => part !== '')
  const measure = text(fields.measure)
  const column = text(fields.column)
  if (measure !== '' && measure !== 'count' && column !== '') {
    parts.push(
      words && MEASURES.has(measure) ? words(measure, { column }) : `${measure}(${column})`
    )
  }
  const groups = Array.isArray(fields.group_by)
    ? fields.group_by.map(text).filter((group) => group !== '')
    : []
  const datePart = text(fields.date_part)
  if (groups.length > 0) {
    const names = groups.join(' / ')
    if (datePart === '') parts.push(names)
    else
      parts.push(
        words && DATE_PARTS.has(datePart)
          ? words(datePart, { column: names })
          : `${names} (${datePart})`
      )
  }
  const limit = text(fields.limit)
  const order = text(fields.order)
  if (order !== '' || limit !== '') parts.push(`${order === 'asc' ? '↑' : '↓'}${limit}`)
  return parts.join(' · ')
}

export interface StepDuration {
  unit: 'short' | 'seconds' | 'minutes'
  value: number
  seconds: number
}

/** How long a step took, as a person would say it: "briefly", "4 s", "1 min 6 s". */
export function stepDuration(ms: number): StepDuration {
  const total = Math.max(0, Math.round(ms / 1000))
  if (total < 1) return { unit: 'short', value: 0, seconds: 0 }
  if (total < 60) return { unit: 'seconds', value: total, seconds: total }
  return { unit: 'minutes', value: Math.floor(total / 60), seconds: total % 60 }
}

/**
 * The answer without the sentences the run wrote between its steps: the list
 * above the answer shows those. A text that does not start with them is left
 * as it is. A sentence that is not there is passed over: a first reply that
 * owed a web search stands in the list only.
 */
export function answerWithoutSaid(answer: string, steps: RunStep[]): string {
  let rest = answer
  for (const step of steps) {
    if (step.kind !== 'said') continue
    const start = rest.trimStart()
    if (!start.startsWith(step.text)) continue
    rest = start.slice(step.text.length)
  }
  return rest === answer ? answer : rest.trimStart()
}

/** What a running tool does, in a word the header can show while it runs. */
export type ToolActivity = 'search' | 'read' | 'make' | 'media' | 'send' | 'code' | 'tool'

const ACTIVITY: Readonly<Record<string, ToolActivity>> = {
  web_search: 'search',
  search_mail: 'search',
  knowledge_search: 'search',
  conversation_search: 'search',
  project_notes: 'search',
  list_files: 'search',
  connected_tools: 'search',
  web_fetch: 'read',
  read_document: 'read',
  analyze_image: 'read',
  fetch_from_folder: 'read',
  query_table: 'read',
  create_image: 'media',
  create_video: 'media',
  create_speech: 'media',
  create_document: 'make',
  edit_document: 'make',
  export_pdf: 'make',
  combine_pdf: 'make',
  add_to_calendar: 'make',
  add_to_knowledge: 'make',
  project_plan: 'make',
  send_mail: 'send',
  save_to_folder: 'send',
  share_link: 'send',
  save_to_notion: 'send',
  send_to_platform: 'send',
  run_code: 'code',
  code_execution: 'code',
}

export function toolActivity(tool: string): ToolActivity {
  return ACTIVITY[tool] ?? 'tool'
}
