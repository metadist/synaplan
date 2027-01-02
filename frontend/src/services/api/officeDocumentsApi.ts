/**
 * "New document" in the library: an empty Word, Excel or PowerPoint file for
 * the office editor to open.
 */
import type { z } from 'zod'
import { FileNewOfficeDocumentResponseSchema } from '@/generated/api-schemas'
import { httpClient } from './httpClient'

export type OfficeDocumentKind = 'docx' | 'xlsx' | 'pptx'
export type NewOfficeDocument = z.infer<typeof FileNewOfficeDocumentResponseSchema>

/** `folder` is the folder of the library, or '' for none. */
export const createOfficeDocument = (
  kind: OfficeDocumentKind,
  name: string,
  folder: string
): Promise<NewOfficeDocument> =>
  httpClient('/api/v1/files/office-documents', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ kind, name, group_key: folder || null }),
    schema: FileNewOfficeDocumentResponseSchema,
  })
