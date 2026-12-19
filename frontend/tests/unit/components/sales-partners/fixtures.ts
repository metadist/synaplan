import type {
  PartnerCustomer,
  SalesPartner,
  SalesPartnerPerson,
} from '@/services/api/salesPartnersApi'

/** A partner an administrator added by hand: every action is offered. */
export function partner(overrides: Partial<SalesPartner> = {}): SalesPartner {
  return {
    id: 7,
    slug: 'north',
    name: 'North Resellers',
    status: 'active',
    affiliateRef: null,
    locked: false,
    distributor: null,
    signIn: null,
    customers: 2,
    activeCustomers: 1,
    managers: 1,
    doors: { admin: 2 },
    created: 1765000000,
    updated: 1765000000,
    ...overrides,
  }
}

/** A partner the `PARTNERS` variable names, with a sign-in of its own. */
export function lockedPartner(overrides: Partial<SalesPartner> = {}): SalesPartner {
  return partner({
    id: 1,
    slug: 'alpha',
    name: 'Alpha Schools',
    locked: true,
    distributor: { id: 2, email: 'dist@example.com', signsInThrough: 'alpha' },
    signIn: { enabled: true, listed: true, managerRole: 'partner-admin' },
    customers: 3,
    activeCustomers: 3,
    doors: { oidc: 3 },
    ...overrides,
  })
}

export function person(overrides: Partial<SalesPartnerPerson> = {}): SalesPartnerPerson {
  return {
    id: 31,
    email: 'ada@example.com',
    name: 'Ada',
    status: 'active',
    via: 'admin',
    role: 'customer',
    joined: 1765000000,
    lastActive: null,
    roleVia: null,
    ...overrides,
  }
}

/** A row of the manager's list: no id and no word on who gave a role. */
export function customer(overrides: Partial<PartnerCustomer> = {}): PartnerCustomer {
  return {
    email: 'ada@example.com',
    name: 'Ada',
    status: 'active',
    via: 'oidc',
    role: 'customer',
    joined: 1765000000,
    lastActive: null,
    ...overrides,
  }
}
