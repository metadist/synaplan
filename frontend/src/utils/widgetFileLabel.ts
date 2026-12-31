/** Icon and size label of a file in a widget chat. */
export const getFileIcon = (mimeType: string): string => {
  if (mimeType.startsWith('image/')) return 'heroicons:photo'
  if (mimeType === 'application/pdf') return 'heroicons:document-text'
  if (mimeType.includes('spreadsheet') || mimeType.includes('excel') || mimeType.endsWith('.csv'))
    return 'heroicons:table-cells'
  if (mimeType.includes('document') || mimeType.includes('word')) return 'heroicons:document'
  return 'heroicons:paper-clip'
}

export const formatFileSize = (bytes: number): string => {
  if (bytes < 1024) return bytes + ' B'
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB'
  return (bytes / (1024 * 1024)).toFixed(1) + ' MB'
}
