import { lastNavDestination, type NavChild } from './useNavItems'

/** Admin pages: everything under /admin, and the first-run setup page. */
export function isOperatePath(path: string): boolean {
  return path.startsWith('/admin') || path === '/setup'
}

/**
 * Where the Admin rail icon goes: the last Admin page that is still listed,
 * else the first entry. A remembered page outside Admin, such as the old
 * meeting-notes link to /plugins/synascriber, is not reopened.
 */
export function operateHomePath(children: NavChild[], isListed: (path: string) => boolean): string {
  const last = lastNavDestination('operate')
  if (last && isOperatePath(last) && isListed(last)) return last
  return children[0]?.path ?? '/admin'
}
