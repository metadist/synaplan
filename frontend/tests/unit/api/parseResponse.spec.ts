import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { z } from 'zod'
import { ListAdminSignupCodesResponseSchema } from '@/generated/api-schemas'
import { parseResponse } from '@/services/api/parseResponse'

const schema = z.object({
  success: z.literal(true),
  rows: z.array(
    z.object({
      id: z.number(),
      level: z.enum(['NEW', 'PRO']),
      via: z.enum(['web', 'app']).nullable().optional(),
      note: z.string().default('none'),
    })
  ),
})

const answer = (row: Record<string, unknown>, rest: Record<string, unknown> = {}) => ({
  success: true,
  rows: [
    { id: 1, level: 'PRO' },
    { id: 2, level: 'NEW', ...row },
  ],
  ...rest,
})

describe('parseResponse', () => {
  let warn: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(() => warn.mockRestore())

  it('returns a known answer without a warning', () => {
    expect(parseResponse(schema, answer({}), '/x').rows).toHaveLength(2)
    expect(warn).not.toHaveBeenCalled()
  })

  it('keeps a code it does not know, and every other row', () => {
    const data = answer({ level: 'GOLD', via: 'watch' })
    const result = parseResponse(schema, data, '/api/v1/x')

    expect(result.rows).toEqual([
      { id: 1, level: 'PRO', note: 'none' },
      { id: 2, level: 'GOLD', via: 'watch', note: 'none' },
    ])
    expect(data).toEqual(answer({ level: 'GOLD', via: 'watch' }))
    expect(warn).toHaveBeenCalledWith(expect.stringContaining('/api/v1/x'), 'level=GOLD, via=watch')
  })

  it.each([
    ['a missing field', answer({ level: undefined })],
    ['null where a code is required', answer({ level: null })],
    ['a number where a code is required', answer({ level: 5 })],
    ['an empty code', answer({ level: '' })],
    ['a wrong type elsewhere', answer({ level: 'GOLD', id: 'two' })],
    ['another literal', answer({}, { success: false })],
    ['a text where a literal is required', answer({}, { success: 'yes' })],
    ['no object at all', 'GOLD'],
  ])('still refuses %s', (_name, data) => {
    expect(() => parseResponse(schema, data, '/x')).toThrow(z.ZodError)
  })

  it('refuses an unknown discriminator: the shape behind it is unknown too', () => {
    const union = z.object({
      field: z.discriminatedUnion('type', [
        z.object({ type: z.literal('text') }),
        z.object({ type: z.literal('flag') }),
      ]),
    })
    expect(() => parseResponse(union, { field: { type: 'date' } }, '/x')).toThrow(z.ZodError)
  })

  it('refuses when a transform moves the value, instead of returning a stand-in', () => {
    const moved = z.object({ level: z.enum(['NEW', 'PRO']) }).transform(({ level }) => ({
      name: level,
    }))
    expect(() => parseResponse(moved, { level: 'GOLD' }, '/x')).toThrow(z.ZodError)
  })

  it('reads the sign-up codes of a server with a newer plan', () => {
    const code = {
      id: 7,
      prefix: 'R7KQ',
      label: 'Pilot customers',
      level: 'GOLD',
      maxUses: 5,
      uses: 2,
      expiresAt: null,
      active: true,
      codeStored: true,
      state: 'active',
      createdAt: 1761400000,
      createdById: 1,
      createdByEmail: 'admin@example.com',
    }
    const result = parseResponse(
      ListAdminSignupCodesResponseSchema,
      { success: true, codes: [code] },
      '/api/v1/admin/signup-codes'
    )
    expect(result.codes[0]?.level).toBe('GOLD')
  })
})
