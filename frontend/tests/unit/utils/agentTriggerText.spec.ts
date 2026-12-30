import { describe, expect, it } from 'vitest'
import { createI18n } from 'vue-i18n'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import { emptyAgentDraft, type AgentDraft } from '@/services/api/agentsApi'
import {
  scheduleName,
  scheduleSentence,
  scheduleTime,
  suggestAgentName,
  testMessages,
  type TriggerSchedule,
} from '@/utils/agentTriggerText'

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  messages: { en: asI18nSchema(loadAllMessages('en')) },
})
const { t: translate } = i18n.global as unknown as { t: Parameters<typeof scheduleSentence>[1] }
const t: typeof translate = (key, named) => translate(key, named ?? {})
const schedule = (item: object) => ({ id: 'sch-1', enabled: true, ...item }) as TriggerSchedule

describe('scheduleSentence', () => {
  it.each([
    [{ every: { unit: 'hour' } }, 'Every hour'],
    [{ every: { unit: 'day', at: '07:00' } }, 'Every day at 07:00'],
    [{ every: { unit: 'weekday', at: '07:30' } }, 'Every weekday at 07:30'],
    [{ every: { unit: 'week', on: 'friday', at: '16:00' } }, 'Every Friday at 16:00'],
    [{ every: { unit: 'month', on: '15', at: '09:00' } }, 'Every month on day 15 at 09:00'],
    [{ cron: '0 7 * * *' }, 'Every day at 07:00'],
    [{ cron: '30 8 * * 1-5' }, 'Every weekday at 08:30'],
    [{ cron: '0 9 * * 7' }, 'Every Sunday at 09:00'],
    [{ cron: '0 6 1 * *' }, 'Every month on day 1 at 06:00'],
    [{ cron: '5 * * * *' }, 'Every hour'],
  ])('reads %j', (item, sentence) => {
    expect(scheduleSentence(schedule(item), t)).toBe(sentence)
  })

  it.each(['*/20 7 * * *', '0 7 * 3 *', '0 7 1 * 1', '0 7,19 * * *'])(
    'names the schedule when %s is none of the choices',
    (cron) => {
      expect(scheduleSentence(schedule({ cron, name: 'Morning news' }), t)).toBe(
        'Schedule: Morning news'
      )
    }
  )
})

describe('testMessages', () => {
  const draft = (change: (draft: AgentDraft) => void): AgentDraft => {
    const made = emptyAgentDraft()
    change(made)
    return made
  }

  it('starts with what a schedule asks for, and looks it up like the scheduled run', () => {
    const messages = testMessages(
      draft((d) => {
        d.triggers.schedules = [
          schedule({ instruction: ' Collect the news ' }),
          schedule({ id: 'sch-2', enabled: false, instruction: 'Switched off' }),
        ]
        d.behaviour.starterPrompts = ['What is new?', 'Collect the news', '']
      })
    )

    expect(messages).toEqual([
      { text: 'Collect the news', searches: true },
      { text: 'What is new?', searches: false },
    ])
  })

  it('looks nothing up for an agent that may not', () => {
    const messages = testMessages(
      draft((d) => {
        d.tools.internet = false
        d.triggers.schedules = [schedule({ instruction: 'Collect the news' })]
      })
    )
    expect(messages).toEqual([{ text: 'Collect the news', searches: false }])
  })

  it('has nothing for an empty agent', () => {
    expect(testMessages(emptyAgentDraft())).toEqual([])
    expect(testMessages(undefined)).toEqual([])
  })
})

describe('scheduleName', () => {
  it.each([
    [
      'Collect the most important open-source news of the last 24 hours. Five items, one sentence each.',
      'Collect the most important open-source news of the last 24 hours',
    ],
    ['  Mail me a summary\nwith links ', 'Mail me a summary'],
    [
      'Sammle Termine, z. B. von Dr. Meyer. Dann fasse zusammen.',
      'Sammle Termine, z. B. von Dr. Meyer',
    ],
    [
      'Look through every open support ticket of the last seven days, group them by product, and count them',
      'Look through every open support ticket of the last seven days, group…',
    ],
    ['x'.repeat(100), `${'x'.repeat(69)}…`],
    ['', ''],
  ])('names %j', (instruction, name) => {
    expect(scheduleName(instruction)).toBe(name)
  })
})

describe('suggestAgentName', () => {
  it.each([
    ['answer customers politely', 'Answer customers politely'],
    ['every morning at 7, mail me the open-source news', 'Every morning at 7, mail'],
    [
      'search the web for open-source news of the last 24 hours',
      'Search the web for open-source news',
    ],
    ['nur mal so an uns zum von der wie das ist', 'Nur'],
    ['ürünleri karşılaştır. Sonra listele.', 'Ürünleri karşılaştır'],
    ['', ''],
  ])('suggests a name for %j', (task, name) => {
    expect(suggestAgentName(task)).toBe(name)
  })
})

describe('scheduleTime', () => {
  it('keeps the minute of an hourly schedule', () => {
    expect(scheduleTime(schedule({ cron: '5 * * * *' }))).toEqual({
      unit: 'hour',
      on: '',
      at: '00:05',
    })
  })
})
