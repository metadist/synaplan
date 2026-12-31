import { beforeEach, describe, expect, it } from 'vitest'
import { usePendingFolders } from '@/composables/usePendingFolders'
import { setDraftAccount } from '@/services/draftStorage'

const UNOWNED = 'synaplan:files:pending-folders'
const names = () => usePendingFolders().pendingFolders.value

describe('usePendingFolders', () => {
  beforeEach(() => {
    localStorage.clear()
    setDraftAccount(null)
    setDraftAccount(2)
  })

  it('shows an empty folder to the account that made it and to no other', () => {
    usePendingFolders().setPendingFolders(['Divorce'])

    setDraftAccount(null)
    setDraftAccount(3)
    expect(names()).toEqual([])

    setDraftAccount(null)
    setDraftAccount(2)
    expect(names()).toEqual(['Divorce'])
  })

  it('changes with the account while the Library is open', () => {
    const { pendingFolders, setPendingFolders } = usePendingFolders()
    setPendingFolders(['Divorce'])

    setDraftAccount(3)
    expect(pendingFolders.value).toEqual([])
    setPendingFolders(['Taxes'])

    setDraftAccount(2)
    expect(pendingFolders.value).toEqual(['Divorce'])
  })

  it('gives the list of an earlier version to the first account only', () => {
    localStorage.setItem(UNOWNED, JSON.stringify(['Old', 'Own']))
    localStorage.setItem(`${UNOWNED}:u2`, JSON.stringify(['Own']))

    expect(names()).toEqual(['Own', 'Old'])
    expect(localStorage.getItem(UNOWNED)).toBeNull()

    setDraftAccount(3)
    expect(names()).toEqual([])
  })

  it('leaves no slot behind when the last empty folder is gone', () => {
    const { setPendingFolders } = usePendingFolders()
    setPendingFolders(['Divorce'])
    setPendingFolders([])

    expect(localStorage.length).toBe(0)
  })
})
