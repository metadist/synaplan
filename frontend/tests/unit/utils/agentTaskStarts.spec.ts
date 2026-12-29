import { describe, expect, it } from 'vitest'
import { emptyAgentDraft, type AgentDraft, type AgentTriggers } from '@/services/api/agentsApi'
import { startsOnPublish } from '@/utils/agentTaskStarts'

const row = (id: string, status: string, kind = 'schedule', savedTaskId: number | null = 5) => ({
  id,
  kind,
  status,
  savedTaskId,
  target: { kind, name: `Name of ${id}`, id },
})

const state = (rows: AgentTriggers['rows'], savedTasksEnabled = true): AgentTriggers => ({
  savedTasksEnabled,
  availableKinds: [],
  rows,
})

function draft(triggers: Record<string, unknown>): AgentDraft {
  return { ...emptyAgentDraft(), triggers } as AgentDraft
}

describe('startsOnPublish', () => {
  const triggers = draft({
    events: [
      { id: 'rule', kind: 'mail', mailbox: '4:7', rule: {} },
      { id: 'department', kind: 'mail', mailbox: '4:7', department: 'Sales' },
    ],
    schedules: [
      { id: 'off', name: 'Off' },
      { id: 'paused', name: 'Paused' },
      { id: 'on', name: 'On' },
      { id: 'draft-off', name: 'Draft off', enabled: false },
      { id: 'new', name: 'New' },
    ],
  })

  it('names the tasks that are off now and on in the draft', () => {
    const rows = [
      row('rule', 'off', 'mail'),
      row('department', 'off', 'mail'),
      row('off', 'off'),
      row('paused', 'paused_auto'),
      row('on', 'on'),
      row('draft-off', 'off'),
      row('new', 'off', 'schedule', null),
      row('removed', 'off'),
    ]
    expect(startsOnPublish(triggers, state(rows))).toEqual([
      { kind: 'mail', name: 'Name of rule' },
      { kind: 'schedule', name: 'Name of off' },
      { kind: 'schedule', name: 'Name of paused' },
    ])
  })

  it('names none while saved tasks are switched off, and none without a draft', () => {
    expect(startsOnPublish(triggers, state([row('off', 'off')], false))).toEqual([])
    expect(startsOnPublish(null, state([row('off', 'off')]))).toEqual([])
  })
})
