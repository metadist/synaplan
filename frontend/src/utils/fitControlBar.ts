/**
 * How the single composer control row gives up space.
 *
 * The tools summary leaves first. The model name collapses to the service
 * icon and chevron only when the row still does not fit. Plus, files, the
 * microphone and send stay.
 */
export interface ControlBarFit {
  hideToolsSummary: boolean
  collapseModelName: boolean
}

/** `fits` draws the row in the given state and says whether it has room. */
export async function chooseControlBarFit(
  fits: (state: ControlBarFit) => Promise<boolean>
): Promise<ControlBarFit> {
  const full = { hideToolsSummary: false, collapseModelName: false }
  if (await fits(full)) return full
  const noSummary = { hideToolsSummary: true, collapseModelName: false }
  if (await fits(noSummary)) return noSummary
  return { hideToolsSummary: true, collapseModelName: true }
}
