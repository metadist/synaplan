import { createI18n } from 'vue-i18n'
import chat from '@/i18n/locales/en/chat.json'
import core from '@/i18n/locales/en/core.json'
import files from '@/i18n/locales/en/files.json'
import type { BoardItem, BoardItemsPart } from '@/services/api/projectBoardApi'
import type { ProjectItem, ProjectSourceItem, ProjectSourcesPart } from '@/services/api/projectsApi'

/** A project as the list answers it. */
export function projectItem(overrides: Partial<ProjectItem> = {}): ProjectItem {
  return {
    id: '00000000-0000-4000-8000-0000000000aa',
    name: 'New kitchen',
    description: null,
    instructions: null,
    pinned: false,
    timezone: 'Europe/Berlin',
    currency: 'EUR',
    createdAt: '2026-12-01T09:00:00+00:00',
    updatedAt: '2026-12-01T09:00:00+00:00',
    ...overrides,
  }
}

/**
 * When a used-up limit frees again: 15 January 2027, 12:00:30 in UTC. Noon,
 * so the day is the same in the time zone a test runs in.
 */
export const RESET_AT = Date.UTC(2027, 0, 15, 12, 0, 30) / 1000

export function projectFile(overrides: Partial<ProjectSourceItem> = {}): ProjectSourceItem {
  return {
    id: 7,
    name: 'Offer.pdf',
    kind: 'file',
    state: 'ready',
    reason: null,
    failure: null,
    sourceUrl: null,
    fetchedAt: null,
    size: 2048,
    createdAt: 1,
    group: null,
    summary: null,
    origin: 'upload',
    parentId: null,
    attachments: 0,
    mail: null,
    calendar: null,
    takenAt: null,
    thumbUrl: null,
    sorting: false,
    ...overrides,
  }
}

/** An open task of a board, without a day. */
export function boardItem(overrides: Partial<BoardItem> = {}): BoardItem {
  return {
    id: '00000000-0000-4000-8000-000000000001',
    kind: 'task',
    state: 'open',
    parentId: null,
    sort: null,
    visibility: 'project',
    waitingSince: null,
    title: 'Buy a rake',
    detail: null,
    startAt: null,
    endAt: null,
    dueAt: null,
    allDay: true,
    rrule: null,
    place: null,
    contact: null,
    amount: null,
    estimated: false,
    sourceKind: 'message',
    sourceChat: null,
    sourceFile: null,
    sourceFileGone: false,
    proposedChange: null,
    proposedChangeFile: null,
    proposedChangeFileGone: false,
    createdAt: '2026-12-01T09:00:00+00:00',
    updatedAt: '2026-12-01T09:00:00+00:00',
    ...overrides,
  }
}

/** A part of a board's items as the server answers it: the whole list, unless one follows. */
export function itemsPart(
  items: BoardItem[],
  next: string | null = null,
  openLeft = false
): BoardItemsPart {
  return { items, next, openLeft }
}

/** The same for a project's files. */
export function filesPart(
  sources: ProjectSourceItem[],
  next: string | null = null
): ProjectSourcesPart {
  return { sources, next }
}

/** The page's own English copy, so a test reads what a person reads. */
export function englishI18n() {
  return createI18n({
    legacy: false,
    locale: 'en',
    missingWarn: false,
    fallbackWarn: false,
    messages: { en: { ...core, ...chat, files: files.files } },
  })
}
