/** Heroicon of a file in a widget chat, by its MIME type. */
export const getWidgetFileIcon = (mimeType: string): string => {
  if (mimeType.startsWith('image/')) return 'heroicons:photo'
  if (mimeType === 'application/pdf') return 'heroicons:document-text'
  if (mimeType.includes('spreadsheet') || mimeType.includes('excel') || mimeType === 'text/csv')
    return 'heroicons:table-cells'
  if (mimeType.includes('document') || mimeType.includes('word')) return 'heroicons:document'
  return 'heroicons:paper-clip'
}
