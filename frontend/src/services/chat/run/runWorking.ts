/**
 * What the bird at work shows while a chat run works: the scene of what the
 * run does now, how far its plan has got, and how long it has worked.
 */
import { makesMedia, type RunCardState, type RunPlanItem } from './runCard'
import { toolActivity, type ToolActivity } from './runSteps'

/** A run that calls no tool thinks or writes; otherwise its tool says what it does. */
export type WorkingScene = 'think' | ToolActivity

export function workingScene(card: RunCardState): WorkingScene {
  if (makesMedia(card)) return 'media'
  const now = card.calling?.[0]
  if (now === undefined) return 'think'
  return now === 'wait_for_media' ? 'media' : toolActivity(now)
}

export interface PlanProgress {
  done: number
  total: number
  /** 0 to 1. The item underway counts half, so the track moves when work starts on it. */
  share: number
}

/** How far the plan has got; null while the run keeps no plan. */
export function planProgress(plan: RunPlanItem[]): PlanProgress | null {
  if (plan.length === 0) return null
  const done = plan.filter((item) => item.state === 'done').length
  const underway = plan.some((item) => item.state === 'in_progress') ? 0.5 : 0
  return { done, total: plan.length, share: Math.min(1, (done + underway) / plan.length) }
}

/** Worked time as a clock shows it: "0:07", "12:34", "1:02:03". A start in the future reads "0:00". */
export function workedClock(ms: number): string {
  const total = Math.max(0, Math.floor(ms / 1000))
  const hours = Math.floor(total / 3600)
  const minutes = Math.floor((total % 3600) / 60)
  const seconds = String(total % 60).padStart(2, '0')
  return hours > 0
    ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}`
    : `${minutes}:${seconds}`
}
