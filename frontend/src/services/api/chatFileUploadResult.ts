import type { PartialReadCoverage } from '@/utils/partialRead'

/** What `POST /api/v1/messages/upload-file` answers for one staged chat file. */
export interface ChatFileUploadResult {
  success: boolean
  file_id: number
  filename: string
  size: number
  mime: string
  file_type: string
  status: string
  extracted_text_length: number
  extraction_error?: 'audio_transcription_failed' | 'document_extraction_failed'
  speech_failure?: 'speech_off' | 'binary_missing' | 'model_missing' | 'transcription_failed'
  extraction_strategy?: string
  /** Set when only part of a document could be read. */
  extraction_quality?: 'partial'
  extraction_coverage?: PartialReadCoverage
  text?: string
  language?: string
  duration?: number
}
