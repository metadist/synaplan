/**
 * Orders of Admin → People → Users, as `GET /api/v1/admin/users?sort=` takes
 * them (`App\Model\AdminUserSort`). The server lists the newest accounts
 * first for any other value. Kept apart from `adminApi` so a test that mocks
 * the API still renders the list.
 */
export const ADMIN_USER_SORTS = ['newest', 'lastActive', 'inactive'] as const

export type AdminUserSort = (typeof ADMIN_USER_SORTS)[number]
