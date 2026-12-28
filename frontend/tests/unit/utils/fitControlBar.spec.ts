import { describe, expect, it } from 'vitest'
import { chooseControlBarFit } from '@/utils/fitControlBar'

describe('chooseControlBarFit', () => {
  it('keeps the tools summary and the model name when the row fits', async () => {
    expect(await chooseControlBarFit(async () => true)).toEqual({
      hideToolsSummary: false,
      collapseModelName: false,
    })
  })

  it('hides the tools summary before it collapses the model name', async () => {
    expect(await chooseControlBarFit(async (state) => state.hideToolsSummary)).toEqual({
      hideToolsSummary: true,
      collapseModelName: false,
    })
  })

  it('collapses the model name only after the summary is already gone', async () => {
    expect(await chooseControlBarFit(async (state) => state.collapseModelName)).toEqual({
      hideToolsSummary: true,
      collapseModelName: true,
    })
  })
})
