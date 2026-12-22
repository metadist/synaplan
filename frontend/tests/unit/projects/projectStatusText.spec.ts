import { describe, expect, it } from 'vitest'
import { statusAsOfText, statusLanguage, statusParts } from '@/utils/projectStatusText'
import { boardItem, englishI18n } from './fixtures'
import { createI18n } from 'vue-i18n'
import de from '@/i18n/locales/de/chat.json'

const id = (n: number) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`
const t = englishI18n().global.t
const german = createI18n({ legacy: false, locale: 'de', messages: { de: { ...de } } }).global.t

/** Tuesday 22 December 2026, 14:00, in the time of the screen. */
const NOW = new Date(2026, 11, 22, 14, 0)

function words(text: string, now = NOW, items = [boardItem()]): string {
  return statusParts(text, items, now, 'en', t)
    .map((part) => (part.item ? `<${part.text}>` : part.text))
    .join('')
}

describe('the written status of a project, put into words', () => {
  it('leads to an open task or date and keeps the words of anything else plain', () => {
    const items = [
      boardItem({ id: id(1), title: 'Tiles' }),
      boardItem({ id: id(2), kind: 'date', title: 'Notary' }),
      boardItem({ id: id(3), state: 'done' }),
      boardItem({ id: id(4), kind: 'decision' }),
      boardItem({ id: id(5), state: 'proposed' }),
    ]
    const text = [1, 2, 3, 4, 5, 6].map((n) => `[[item:${id(n)}|w${n}]]`).join(' ')

    const parts = statusParts(text, items, NOW, 'en', t)

    expect(parts.map((part) => [part.text, part.item?.id])).toEqual([
      ['w1', id(1)],
      [' ', undefined],
      ['w2', id(2)],
      [' w3 w4 w5 w6', undefined],
    ])
  })

  it('counts "for four days" on the day it is read', () => {
    const text = 'The tiles wait [[since:2026-12-18]].'

    expect(words(text)).toBe('The tiles wait for 4 days.')
    expect(words(text, new Date(2026, 11, 23, 0, 1))).toBe('The tiles wait for 5 days.')
    expect(words('Waits [[since:2026-12-21]].')).toBe('Waits for one day.')
    expect(words('Waits [[since:2026-12-22]].')).toBe('Waits since today.')
    expect(words('Waits [[since:2026-12-25]].')).toBe('Waits since today.')
  })

  it('names a near day by its word and any other by its date', () => {
    expect(words('Due [[on:2026-12-22]].')).toBe('Due today.')
    expect(words('Due [[on:2026-12-23]].')).toBe('Due tomorrow.')
    expect(words('Due [[on:2026-12-21]].')).toBe('Due yesterday.')
    expect(words('Due [[on:2026-12-28]].')).toBe('Due on Monday, December 28.')
    expect(words('Due [[on:2027-01-04]].')).toBe('Due on Monday, January 4, 2027.')
    expect(words('Due [[on:2026-12-23]].', new Date(2026, 11, 23, 9, 0))).toBe('Due today.')
  })

  it('reads a time in the time of the screen', () => {
    const at = new Date(2026, 11, 23, 10, 0).toISOString()

    expect(words(`Notary [[on:${at}]].`)).toBe('Notary tomorrow at 10:00 AM.')
  })

  it('starts a sentence with a capital letter', () => {
    expect(words('[[on:2026-12-23]] the notary comes. [[since:2026-12-18]] the tiles wait.')).toBe(
      'Tomorrow the notary comes. For 4 days the tiles wait.'
    )
  })

  it('drops a word of time the model wrote before a phrase that brings its own', () => {
    expect(words('Waiting on Anna since [[since:2026-12-22]].')).toBe(
      'Waiting on Anna since today.'
    )
    expect(words('Waiting since [[since:2026-12-18]], due On [[on:2026-12-28]].')).toBe(
      'Waiting for 4 days, due on Monday, December 28.'
    )
    expect(words('Call them on [[on:2026-12-23]]. On [[on:2026-12-22]] nothing.')).toBe(
      'Call them tomorrow. Today nothing.'
    )
    expect(words('Go on. [[on:2026-12-23]] it starts, the season [[on:2026-12-23]].')).toBe(
      'Go on. Tomorrow it starts, the season tomorrow.'
    )
    expect(
      statusParts(
        'Fällig am [[on:2026-12-23]], wartet seit [[since:2026-12-18]].',
        [],
        NOW,
        'de',
        german
      )
        .map((part) => part.text)
        .join('')
    ).toBe('Fällig morgen, wartet seit 4 Tagen.')
  })

  it('leaves out a marker it cannot read and keeps the rest', () => {
    expect(words('Due [[on:2026-02-31]] or [[since:soon]] or [[on:nonsense]].')).toBe(
      'Due  or  or .'
    )
    expect(words('No marker at all.')).toBe('No marker at all.')
  })

  it('speaks German', () => {
    const text = 'Der Notar kommt [[on:2026-12-28]], die Fliesen warten [[since:2026-12-18]].'

    expect(
      statusParts(text, [], NOW, 'de', german)
        .map((part) => part.text)
        .join('')
    ).toBe('Der Notar kommt am Montag, 28. Dezember, die Fliesen warten seit 4 Tagen.')
  })

  it('reads the language a status is written in and does not show it', () => {
    expect(statusLanguage('[[lang:es]]El notario llega [[on:2026-12-28]].')).toBe('es')
    expect(statusLanguage('The notary is next.')).toBeNull()
    expect(statusLanguage('Next [[lang:es]].')).toBeNull()
    expect(words('[[lang:es]]The notary is next.')).toBe('The notary is next.')
  })

  it('writes the date out where the sentence hangs a word for "date" on it', () => {
    expect(words('Arama [[on:2026-12-23]] tarihine kadar yapılmalı.')).toBe(
      'Arama on Wednesday, December 23 tarihine kadar yapılmalı.'
    )
    expect(words('Arama [[on:2026-12-23]] için planlandı.')).toBe('Arama tomorrow için planlandı.')
  })

  it('says when the status was written', () => {
    expect(statusAsOfText(new Date(2026, 11, 22, 9, 5), NOW, 'en', t)).toBe(
      'As of today, 09:05 AM.'
    )
    expect(statusAsOfText(new Date(2026, 11, 20, 9, 5), NOW, 'en', t)).toBe(
      'As of Sun, Dec 20, 09:05 AM.'
    )
    expect(statusAsOfText(new Date(2026, 11, 22, 9, 5), NOW, 'de', german)).toBe(
      'Stand heute, 09:05 Uhr.'
    )
  })
})
