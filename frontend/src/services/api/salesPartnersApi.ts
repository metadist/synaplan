import { z } from 'zod'
import {
  CreateAdminPartnerResponseSchema,
  DeleteAdminPartnerResponseSchema,
  DeleteAdminPartnerUserResponseSchema,
  GetDistributorOverviewResponseSchema,
  ListAdminPartnerUsersResponseSchema,
  ListAdminPartnersResponseSchema,
  ListPartnerUsersResponseSchema,
  PutAdminPartnerUserResponseSchema,
  UpdateAdminPartnerResponseSchema,
  type createAdminPartner_Body,
  type putAdminPartnerUser_Body,
  type updateAdminPartner_Body,
} from '@/generated/api-schemas'
import { ApiError, httpClient } from './httpClient'

/**
 * The sales-partner registry (operator > distributor > partner > customer).
 * Not the federation page: that one is `partnersApi`.
 */
export type SalesPartnerList = z.infer<typeof ListAdminPartnersResponseSchema>
export type SalesPartner = SalesPartnerList['partners'][number]
export type SalesPartnerCreate = z.infer<typeof createAdminPartner_Body>
export type SalesPartnerChanges = z.infer<typeof updateAdminPartner_Body>
export type SalesPartnerPeoplePage = z.infer<typeof ListAdminPartnerUsersResponseSchema>
export type SalesPartnerPerson = SalesPartnerPeoplePage['users'][number]
export type PartnerRole = z.infer<typeof putAdminPartnerUser_Body>['role']
export type DistributorOverview = z.infer<typeof GetDistributorOverviewResponseSchema>
export type PartnerCustomersPage = z.infer<typeof ListPartnerUsersResponseSchema>
export type PartnerCustomer = PartnerCustomersPage['users'][number]

export const PARTNER_PEOPLE_PER_PAGE = 50

/** What both people lists answer about the page they hold. */
type PeoplePage = Pick<PartnerCustomersPage, 'total' | 'page' | 'perPage'> & {
  users: readonly unknown[]
}

/**
 * Asks for a page of people. A list that shrank since the pager was drawn
 * can leave the asked page past the end: it comes back empty while people
 * are left on earlier pages. Then the last page that holds somebody is
 * asked for instead, so the screen never says "nobody" with people left.
 */
export async function pageWithinRange<T extends PeoplePage>(
  fetch: (page: number) => Promise<T>,
  page: number
): Promise<T> {
  const data = await fetch(page)
  const last = data.perPage > 0 ? Math.ceil(data.total / data.perPage) : 0
  return data.users.length === 0 && last >= 1 && last < data.page ? fetch(last) : data
}

const ADMIN = '/api/v1/admin/partners'

function pageParams(page: number): Record<string, string> {
  return { page: String(page), perPage: String(PARTNER_PEOPLE_PER_PAGE) }
}

export const salesPartnersApi = {
  list(): Promise<SalesPartnerList> {
    return httpClient(ADMIN, { schema: ListAdminPartnersResponseSchema })
  },

  async create(partner: SalesPartnerCreate): Promise<SalesPartner> {
    const data = await httpClient(ADMIN, {
      method: 'POST',
      body: JSON.stringify(partner),
      schema: CreateAdminPartnerResponseSchema,
    })
    return data.partner
  },

  async update(id: number, changes: SalesPartnerChanges): Promise<SalesPartner> {
    const data = await httpClient(`${ADMIN}/${id}`, {
      method: 'PATCH',
      body: JSON.stringify(changes),
      schema: UpdateAdminPartnerResponseSchema,
    })
    return data.partner
  },

  async remove(id: number): Promise<void> {
    await httpClient(`${ADMIN}/${id}`, {
      method: 'DELETE',
      schema: DeleteAdminPartnerResponseSchema,
    })
  },

  people(id: number, page: number): Promise<SalesPartnerPeoplePage> {
    return httpClient(`${ADMIN}/${id}/users`, {
      params: pageParams(page),
      schema: ListAdminPartnerUsersResponseSchema,
    })
  },

  /** Links an account to the partner, moves it there, or changes its role. */
  async putPerson(id: number, email: string, role: PartnerRole): Promise<void> {
    await httpClient(`${ADMIN}/${id}/users`, {
      method: 'PUT',
      body: JSON.stringify({ email, role }),
      schema: PutAdminPartnerUserResponseSchema,
    })
  },

  async removePerson(id: number, userId: number): Promise<void> {
    await httpClient(`${ADMIN}/${id}/users/${userId}`, {
      method: 'DELETE',
      schema: DeleteAdminPartnerUserResponseSchema,
    })
  },

  /** Numbers per partner for a distributor. The answer holds no account. */
  distributorOverview(): Promise<DistributorOverview> {
    return httpClient('/api/v1/distributor/overview', {
      schema: GetDistributorOverviewResponseSchema,
    })
  },

  /** The customers of the partner the signed-in account manages. Read only. */
  customers(page: number): Promise<PartnerCustomersPage> {
    return httpClient('/api/v1/partner/users', {
      params: pageParams(page),
      schema: ListPartnerUsersResponseSchema,
    })
  },
}

/** The `code` of a refused change (`PARTNER_PAUSED`, ...), when the server sent one. */
export function partnerRefusalCode(err: unknown): string | undefined {
  return err instanceof ApiError ? err.code : undefined
}
