/** File systems take 255 bytes; the rest is room for a number or a timestamp. */
const MAX_FILENAME_BYTES = 200
const MAX_EXTENSION_BYTES = 20

/** Control characters, and marks that turn the reading direction. */
const INVISIBLE_CHARACTERS = /[\p{Cc}\u200E\u200F\u202A-\u202E\u2066-\u2069]/gu
/** Android refuses these in its shared Documents folder. */
const REFUSED_CHARACTERS = /[<>:"|?*]/g

/**
 * A name as it really is: with a mark that turns the reading direction,
 * `invoice<mark>fdp.exe` reads like a PDF.
 */
export function stripInvisibleCharacters(filename: string): string {
  return filename.replace(INVISIBLE_CHARACTERS, '')
}

/**
 * Make a name safe to store. It can come from a stranger (a visitor of a chat
 * widget), so it must not leave the target folder, hide the file or be one the
 * file system refuses.
 */
export function sanitizeFilename(filename: string): string {
  const base = filename.split(/[\\/]/).pop() ?? ''
  const clean = stripInvisibleCharacters(base)
    .replace(REFUSED_CHARACTERS, '_')
    .replace(/^[\s.]+/, '')
    .trim()
  return '' !== clean ? shortenFilename(clean) : 'download'
}

/** Cut an overlong name before its extension, so the file still opens. */
function shortenFilename(filename: string): string {
  if (byteLength(filename) <= MAX_FILENAME_BYTES) return filename
  const lastDot = filename.lastIndexOf('.')
  const suffix = lastDot > 0 ? filename.slice(lastDot) : ''
  const extension = byteLength(suffix) <= MAX_EXTENSION_BYTES ? suffix : ''
  let room = MAX_FILENAME_BYTES - byteLength(extension)
  let stem = ''
  for (const character of filename) {
    room -= byteLength(character)
    if (room < 0) break
    stem += character
  }
  return `${stem.trimEnd()}${extension}`
}

function byteLength(text: string): number {
  return new TextEncoder().encode(text).length
}
