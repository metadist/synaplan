import { getConfigSync } from '@/services/api/httpClient'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { extensionOf } from '@/services/filePreview'

/** What Collabora can change and save in the same format. Everything else stays a preview. */
const EDITABLE = ['docx', 'doc', 'odt', 'rtf', 'xlsx', 'xls', 'ods', 'pptx', 'ppt', 'odp']

/**
 * Whether the file can be opened in the office editor
 * (`features.officeEditorEnabled`: OFFICE_PUBLIC_URL and OFFICE_WOPI_URL are set).
 *
 * MOBILE-APP SEAM: the native app does not offer it. Its page has another
 * origin than the one Collabora accepts as the page around the editor.
 */
export function canEditInOffice(filename: string): boolean {
  return (
    getConfigSync().features?.officeEditorEnabled === true &&
    !isNativeApp() &&
    EDITABLE.includes(extensionOf(filename).toLowerCase())
  )
}
