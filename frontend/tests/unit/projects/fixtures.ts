import { createI18n } from 'vue-i18n'
import chat from '@/i18n/locales/en/chat.json'
import core from '@/i18n/locales/en/core.json'
import files from '@/i18n/locales/en/files.json'
import type { ProjectSourceItem } from '@/services/api/projectsApi'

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
    takenAt: null,
    thumbUrl: null,
    sorting: false,
    ...overrides,
  }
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
