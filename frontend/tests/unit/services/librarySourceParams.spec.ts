import { describe, expect, it } from 'vitest'
import {
  AI_CREATED_SOURCE_QUERY,
  LIBRARY_FILTER_SOURCES,
  fileSourceSchema,
  librarySourceParams,
} from '@/services/fileSources'

describe('librarySourceParams', () => {
  it('hides AI-created files unless a source is chosen', () => {
    expect(librarySourceParams('')).toEqual({ excludeSource: AI_CREATED_SOURCE_QUERY })
    expect(AI_CREATED_SOURCE_QUERY).toBe('generated,compute')
  })

  it('uses an explicit source instead of the exclusion', () => {
    expect(librarySourceParams('generated')).toEqual({ source: 'generated' })
    expect(librarySourceParams('web_upload')).toEqual({ source: 'web_upload' })
  })

  it('parses a project source and keeps it out of the source filter', () => {
    for (const source of ['project_file', 'project_link', 'project_text']) {
      expect(fileSourceSchema.safeParse(source).success).toBe(true)
      expect(LIBRARY_FILTER_SOURCES).not.toContain(source)
    }
    expect(LIBRARY_FILTER_SOURCES).toContain('web_upload')
    expect(LIBRARY_FILTER_SOURCES).toContain('mail_attachment')
  })
})
