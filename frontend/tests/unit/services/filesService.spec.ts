import { describe, it, expect, vi, beforeEach } from 'vitest'
import { checkUpload, uploadFiles } from '@/services/filesService'
import { httpClient } from '@/services/api/httpClient'

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getApiBaseUrl: vi.fn(() => 'http://localhost:8000'),
  refreshAccessToken: vi.fn(),
}))

const mockedHttpClient = vi.mocked(httpClient)

describe('filesService', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  describe('checkUpload (pre-flight)', () => {
    it('POSTs filename + size to /api/v1/files/check-upload', async () => {
      mockedHttpClient.mockResolvedValueOnce({
        allowed: true,
        max_file_size: 128 * 1024 * 1024,
        allowed_extensions: ['pdf', 'txt'],
        remaining: 5 * 1024 * 1024,
      })

      const result = await checkUpload('doc.pdf', 1024, 'application/pdf')

      expect(httpClient).toHaveBeenCalledWith('/api/v1/files/check-upload', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ filename: 'doc.pdf', size: 1024, mime: 'application/pdf' }),
      })
      expect(result.allowed).toBe(true)
      expect(result.max_file_size).toBe(128 * 1024 * 1024)
    })

    it('returns the rejection payload unchanged', async () => {
      mockedHttpClient.mockResolvedValueOnce({
        allowed: false,
        reason: 'storage_exceeded',
        message: 'Storage limit exceeded. You have 1 MB remaining, but the file is 5 MB.',
        max_file_size: 128 * 1024 * 1024,
        allowed_extensions: ['pdf'],
        remaining: 1024 * 1024,
      })

      const result = await checkUpload('big.pdf', 5 * 1024 * 1024)

      expect(result.allowed).toBe(false)
      expect(result.reason).toBe('storage_exceeded')
      expect(result.message).toContain('Storage limit exceeded')
    })
  })

  describe('uploadFiles pre-flight integration', () => {
    it('sends nothing when the pre-flight refuses the only file, and names it with its code', async () => {
      mockedHttpClient.mockResolvedValueOnce({
        allowed: false,
        reason: 'storage_exceeded',
        code: 'storage_full',
        message: 'Storage limit exceeded.',
        max_file_size: 128 * 1024 * 1024,
        allowed_extensions: ['pdf'],
        remaining: 0,
      })

      const file = new File(['hello'], 'doc.pdf', { type: 'application/pdf' })

      const result = await uploadFiles({ files: [file], processLevel: 'vectorize' })

      expect(result.success).toBe(false)
      expect(result.files).toEqual([])
      expect(result.errors).toEqual([
        {
          filename: 'doc.pdf',
          code: 'storage_full',
          resetAt: undefined,
          maxSize: 128 * 1024 * 1024,
        },
      ])

      // The check-upload call happened, but the actual /upload call did NOT
      expect(httpClient).toHaveBeenCalledTimes(1)
      expect(httpClient).toHaveBeenCalledWith(
        '/api/v1/files/check-upload',
        expect.objectContaining({ method: 'POST' })
      )
    })

    it('uploads the files that are allowed and names every refused one with its code', async () => {
      mockedHttpClient
        .mockResolvedValueOnce({
          allowed: true,
          max_file_size: 1,
          allowed_extensions: [],
          remaining: 1,
        })
        .mockResolvedValueOnce({
          allowed: false,
          code: 'rate_limited',
          resetAt: 1_800_000_000,
          max_file_size: 128 * 1024 * 1024,
          allowed_extensions: ['pdf'],
          remaining: 1,
        })
      mockedHttpClient.mockResolvedValueOnce({
        allowed: false,
        reason: 'file_too_large',
        code: 'too_large',
        message: 'File too large. Maximum size is 128 MB.',
        max_file_size: 128 * 1024 * 1024,
        allowed_extensions: ['pdf'],
        remaining: 50 * 1024 * 1024,
      })

      const stored = {
        id: 1,
        filename: 'fine.pdf',
        size: 1,
        mime: 'application/pdf',
        path: '/tmp/fine.pdf',
        group_key: 'TEST',
        processing_time_ms: 5,
      }
      mockedHttpClient.mockResolvedValueOnce({
        success: true,
        files: [stored],
        errors: [],
        total_time_ms: 5,
        process_level: 'vectorize',
      })

      const files = ['fine.pdf', 'late.pdf', 'huge.pdf'].map(
        (name) => new File(['x'], name, { type: 'application/pdf' })
      )

      const result = await uploadFiles({ files, processLevel: 'vectorize' })

      const maxSize = 128 * 1024 * 1024
      expect(result.success).toBe(false)
      expect(result.files).toEqual([stored])
      expect(result.errors).toEqual([
        { filename: 'late.pdf', code: 'rate_limited', resetAt: 1_800_000_000, maxSize },
        { filename: 'huge.pdf', code: 'too_large', resetAt: undefined, maxSize },
      ])
      const upload = mockedHttpClient.mock.calls[3]
      expect(upload[0]).toBe('/api/v1/files/upload')
      const sent = (upload[1]?.body as FormData).getAll('files[]') as File[]
      expect(sent.map((file) => file.name)).toEqual(['fine.pdf'])
    })

    it('puts what the server refused on arrival after what the pre-flight refused', async () => {
      mockedHttpClient
        .mockResolvedValueOnce({ allowed: false, code: 'type_refused', max_file_size: 1 })
        .mockResolvedValueOnce({ allowed: true, max_file_size: 1 })
        .mockResolvedValueOnce({
          success: false,
          files: [],
          errors: [
            { filename: 'full.pdf', error: 'Storage limit exceeded.', code: 'storage_full' },
          ],
          total_time_ms: 5,
          process_level: 'vectorize',
        })

      const files = ['tool.exe', 'full.pdf'].map((name) => new File(['x'], name))
      const result = await uploadFiles({ files, processLevel: 'vectorize' })

      expect(result.success).toBe(false)
      expect(result.errors.map(({ filename, code }) => [filename, code])).toEqual([
        ['tool.exe', 'type_refused'],
        ['full.pdf', 'storage_full'],
      ])
    })

    it('proceeds to the upload call when the pre-flight allows it', async () => {
      mockedHttpClient
        .mockResolvedValueOnce({
          allowed: true,
          max_file_size: 128 * 1024 * 1024,
          allowed_extensions: ['pdf'],
          remaining: 100 * 1024 * 1024,
        })
        .mockResolvedValueOnce({
          success: true,
          files: [
            {
              id: 1,
              filename: 'ok.pdf',
              size: 5,
              mime: 'application/pdf',
              path: '/tmp/ok.pdf',
              group_key: 'TEST',
              processing_time_ms: 5,
            },
          ],
          errors: [],
          total_time_ms: 5,
          process_level: 'vectorize',
        })

      const file = new File(['hello'], 'ok.pdf', { type: 'application/pdf' })

      const result = await uploadFiles({
        files: [file],
        groupKey: 'TEST',
        processLevel: 'vectorize',
      })

      expect(result.success).toBe(true)
      // First call = check-upload, second call = actual upload (no onProgress so uses httpClient)
      expect(httpClient).toHaveBeenCalledTimes(2)
      expect(httpClient).toHaveBeenNthCalledWith(
        1,
        '/api/v1/files/check-upload',
        expect.objectContaining({ method: 'POST' })
      )
      expect(httpClient).toHaveBeenNthCalledWith(
        2,
        '/api/v1/files/upload',
        expect.objectContaining({ method: 'POST' })
      )
    })
  })
})
