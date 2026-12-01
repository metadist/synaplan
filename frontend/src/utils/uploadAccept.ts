import { withMailEndings } from '@/composables/useMailFilesFeature'

/** Endings the Files page picker offers; the server's list decides in the end. */
const FILES_ACCEPT =
  '.pdf,.docx,.doc,.xlsx,.xls,.pptx,.ppt,.txt,.md,.ocnote,.csv,.odt,.ods,.odp,.odg,.odf,.rtf,.pages,.numbers,.key,.ics,.jpg,.jpeg,.png,.gif,.webp,.heic,.heif,.mp3,.mp4,.wav,.ogg,.m4a,.webm,.mov,.avi,.mkv,.jar'

/** What the chat composer's attach picker offers. */
const CHAT_ACCEPT =
  'image/*,.heic,.heif,video/*,audio/*,.pdf,.doc,.docx,.txt,.ocnote,.xlsx,.xls,.pptx,.ppt,.jar'

/** What the chat's file selection modal offers for a new upload. */
const PICKER_ACCEPT =
  'image/*,.heic,.heif,video/*,audio/*,.pdf,.doc,.docx,.rtf,.txt,.md,.ocnote,.csv,.xlsx,.xls,.pptx,.ppt,.odt,.ods,.odp,.pages,.numbers,.key,.ics,.jar'

export function filesAccept(): string {
  return withMailEndings(FILES_ACCEPT)
}

export function chatAccept(): string {
  return withMailEndings(CHAT_ACCEPT)
}

export function pickerAccept(): string {
  return withMailEndings(PICKER_ACCEPT)
}

/** What the upload answers for each stored file; only the fields read here. */
interface StoredUpload {
  filename: string
  status?: string
  error?: string
}

/**
 * A file the server stored but could not read (an encrypted mail, a silent
 * recording) still counts as uploaded. Its one sentence must reach the user.
 */
export function unreadUploads(result: { files: StoredUpload[] }): string[] {
  return result.files
    .filter((file) => file.status === 'error' && !!file.error)
    .map((file) => `${file.filename}: ${file.error}`)
}
