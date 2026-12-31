import { expect, type APIRequestContext, type Browser, type Page } from '@playwright/test'
import { URLS, getApiUrl } from '../config/config'
import { CREDENTIALS } from '../config/credentials'
import { getAuthHeaders } from './auth'

/** Gives an account the name others read. */
export async function nameAccount(
  request: APIRequestContext,
  account: { user: string; pass: string },
  first: string
) {
  const headers = await getAuthHeaders(request, account)
  const saved = await request.patch(`${getApiUrl()}/api/v1/profile`, {
    headers,
    data: { firstName: first, lastName: 'Tester' },
  })
  expect(saved.ok(), await saved.text()).toBeTruthy()
}

/** A group with these accounts in it, made by the administrator: people find each other by it. */
export async function groupOf(
  request: APIRequestContext,
  name: string,
  emails: string[]
): Promise<number> {
  const headers = await getAuthHeaders(request, CREDENTIALS.getAdminCredentials())
  const admin = `${getApiUrl()}/api/v1/admin`
  const created = await request.post(`${admin}/groups`, {
    headers,
    data: { name, description: '' },
  })
  expect(created.ok(), await created.text()).toBeTruthy()
  const id = ((await created.json()) as { group: { id: number } }).group.id
  for (const email of emails) {
    const found = await request.get(`${admin}/users?search=${encodeURIComponent(email)}`, {
      headers,
    })
    const { users } = (await found.json()) as { users: { id: number; email: string }[] }
    const userId = users.find((user) => user.email === email)?.id
    const joined = await request.put(`${admin}/groups/${id}/members/${userId}`, {
      headers,
      data: { role: 'member' },
    })
    expect(joined.ok(), await joined.text()).toBeTruthy()
  }
  return id
}

/** A window of its own in which the account is signed in. */
export async function openAs(
  browser: Browser,
  account: { user: string; pass: string }
): Promise<Page> {
  const context = await browser.newContext({ baseURL: URLS.BASE_URL })
  await context.addInitScript(() => localStorage.setItem('sh', '1'))
  const signedIn = await context.request.post(`${getApiUrl()}/api/v1/auth/login`, {
    data: { email: account.user, password: account.pass },
  })
  expect(signedIn.ok()).toBeTruthy()
  return context.newPage()
}
