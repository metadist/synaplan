/**
 * The account levels as the frontend knows them: their order, which are
 * paid, which a checkout sells, and which an administrator may assign.
 *
 * No level list is typed in here. Each one is read from an enum the backend
 * publishes: `App\Model\AccountLevel` feeds the OpenAPI document, and
 * `make -C frontend generate-schemas` turns that into
 * `src/generated/api-schemas.ts`. A level the backend adds is known here
 * after the schemas are generated again. Stores, composables, and components
 * import their level lists from this file and write none of their own;
 * `tests/unit/utils/accountLevels.spec.ts` scans `src/` for one that does.
 *
 * The one level named here is the recommended plan, `RECOMMENDED_LEVEL`.
 */
import {
  AdminSignupCode,
  createAdminSignupCode_Body,
  LevelChangeNotice,
  startPayFirstCheckout_Body,
} from '@/generated/api-schemas'

/** Every level, lowest first. The first is the free level, the last is ADMIN. */
export const LEVEL_ORDER = LevelChangeNotice.shape.level.options

/** The levels between the free level and ADMIN, lowest first. */
export const PAID_LEVELS = LEVEL_ORDER.slice(1, -1)

/** What an administrator, a sign-up code, or a policy tier may give: NEW and the paid levels. */
export const ASSIGNABLE_LEVELS = AdminSignupCode.shape.level.options

/** The levels a checkout may buy. Whether a plan is offered comes from the plans API. */
export const SELLABLE_LEVELS = startPayFirstCheckout_Body.shape.plan.options

/**
 * The levels a new sign-up code may carry: the free level and the levels
 * that are sold. Legacy Pro is not among them. A code made before the seats
 * may still carry it, so a code that exists is read with ASSIGNABLE_LEVELS.
 */
export const NEW_CODE_LEVELS = createAdminSignupCode_Body.shape.level.options

/**
 * The plan a selling page marks as recommended. The mark shows only where
 * this plan is among the plans the plans API offers.
 */
export const RECOMMENDED_LEVEL: (typeof SELLABLE_LEVELS)[number] = 'CORE'

const ADMIN_LEVEL = LEVEL_ORDER[LEVEL_ORDER.length - 1]
const HIGHEST_PAID_LEVEL = PAID_LEVELS[PAID_LEVELS.length - 1]

/**
 * The badge classes of each level (`.badge-*` in `style.css`). Written out
 * in full so a search for a class name finds it.
 */
const LEVEL_BADGES: Record<string, string> = {
  NEW: 'badge-level badge-new',
  EDU: 'badge-level badge-edu',
  CORE: 'badge-level badge-core',
  PRO: 'badge-level badge-pro',
  LPRO: 'badge-level badge-lpro',
  TEAM: 'badge-level badge-team',
  BUSINESS: 'badge-level badge-business',
  ADMIN: 'badge-level badge-admin',
}

type Level = string | null | undefined

function isIn(levels: readonly string[], level: Level): boolean {
  return typeof level === 'string' && levels.includes(level)
}

/** The position of a level in the order, 0 for the free level. -1 for a code that is not a level. */
export function planRank(level: Level): number {
  return typeof level === 'string' ? (LEVEL_ORDER as readonly string[]).indexOf(level) : -1
}

/**
 * True when `level` is `floor` or a level above it. A code that is not a
 * level is at least nothing, and nothing is at least a floor that is not one.
 */
export function isAtLeastLevel(level: Level, floor: string): boolean {
  const floorRank = planRank(floor)
  return floorRank >= 0 && planRank(level) >= floorRank
}

export function isPaidLevel(level: Level): boolean {
  return isIn(PAID_LEVELS, level)
}

export function isSellableLevel(level: Level): boolean {
  return isIn(SELLABLE_LEVELS, level)
}

/** True for a paid level and for ADMIN: the account already has what a plan would give it. */
export function hasPaidOrAdminLevel(level: Level): boolean {
  return isPaidLevel(level) || level === ADMIN_LEVEL
}

/** True when nothing is left to upgrade to: the highest paid level, and ADMIN. */
export function isTopLevel(level: Level): boolean {
  return level === HIGHEST_PAID_LEVEL || level === ADMIN_LEVEL
}

/**
 * True when a paid level has nothing left to buy here: plans are for sale,
 * and none of them ranks above the level. What is for sale differs from
 * install to install, so the caller passes the plans the plans API offers.
 * A plan the order does not know is no step up that can be named.
 */
export function hasHighestPlanForSale(
  level: Level,
  plansForSale: readonly { id: string }[]
): boolean {
  const rank = planRank(level)
  return (
    rank > 0 && plansForSale.length > 0 && plansForSale.every((plan) => planRank(plan.id) <= rank)
  )
}

/**
 * The badge classes for a level. A paid level without a badge of its own
 * gets the PRO badge, so it never reads as the free one. Any other code gets
 * the badge of the free level.
 */
export function levelBadgeClass(level: string): string {
  return LEVEL_BADGES[level] ?? LEVEL_BADGES[isPaidLevel(level) ? 'PRO' : 'NEW']
}
