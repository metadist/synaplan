import type { MessageFile, Part } from '@/stores/history'
import { generatePartId } from '@/utils/mediaParts'
import { buildUploadUrl, isImageFileType, isVideoFileType } from '@/utils/mediaTypes'
import { mediaUrlKey, normalizeMediaUrl } from '@/utils/urlHelper'

/**
 * Pictures and films a chat run made join its answer as files, not as the
 * legacy `file` field: show them in the answer like any generated media, and
 * only there, not again as a thumb under it. Adds the parts in place and
 * returns the files still to list under the answer.
 */
export function showRunMediaInAnswer(parts: Part[], files: MessageFile[]): MessageFile[] {
  const inAnswer = new Set<number>()
  const shown = new Set(
    parts.flatMap((part) =>
      (part.type === 'image' || part.type === 'video') && part.url ? [mediaUrlKey(part.url)] : []
    )
  )
  for (const file of files) {
    const type = isImageFileType(file.fileType, file.fileMime)
      ? 'image'
      : isVideoFileType(file.fileType, file.fileMime)
        ? 'video'
        : null
    const fileUrl = type === null ? '' : buildUploadUrl(file.filePath)
    if (type === null || !fileUrl) continue
    const url = normalizeMediaUrl(fileUrl)
    inAnswer.add(file.id)
    if (shown.has(mediaUrlKey(url))) continue
    shown.add(mediaUrlKey(url))
    // No caption: the run's own answer already says what it made.
    parts.push({ partId: generatePartId(), type, url, generated: true })
  }

  return files.filter((file) => !inAnswer.has(file.id))
}
