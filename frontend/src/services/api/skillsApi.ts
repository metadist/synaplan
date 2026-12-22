import { z } from 'zod'
import { httpClient } from './httpClient'
import {
  GetApiSkillsListResponseSchema,
  PutApiSkillsChooseResponseSchema,
} from '@/generated/api-schemas'

export type SkillOverview = z.infer<typeof GetApiSkillsListResponseSchema>
export type Skill = SkillOverview['skills'][number]
export type SkillChoice = Skill['choices'][number]

export const skillsApi = {
  async list(): Promise<SkillOverview> {
    return httpClient('/api/v1/skills', { schema: GetApiSkillsListResponseSchema })
  },

  async choose(skill: string, choice: SkillChoice): Promise<SkillOverview> {
    return httpClient('/api/v1/skills', {
      method: 'PUT',
      body: JSON.stringify({ skill, choice }),
      schema: PutApiSkillsChooseResponseSchema,
    })
  },
}
