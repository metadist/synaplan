/**
 * Where a page goes when another tab of this browser signed out or in. The
 * router is loaded on demand, as in `httpClient`: the chat widget inlines the
 * auth store and has no router, so there `currentRoute` is missing.
 */

/**
 * The person signed out in another tab: what this one still shows is theirs,
 * and on a shared computer the next person would read it. Pages that are open
 * to everybody stay. A session that only ended moves nobody: the page may hold
 * a form the same person goes on with.
 */
export async function leaveForSignIn(): Promise<void> {
  const { default: router } = await import('@/router')
  const route = router.currentRoute?.value
  if (!route || (route.meta.requiresAuth === false && route.name !== 'chat')) return
  await router.push({ name: 'login' })
}

/** Somebody signed in in another tab: the sign-in form here has nothing left to ask. */
export async function leaveSignInForm(): Promise<void> {
  const { default: router } = await import('@/router')
  const route = router.currentRoute?.value
  // The guard sends a signed-in visitor on to where they wanted to go.
  if (route?.name === 'login') await router.replace({ path: route.fullPath, force: true })
}
