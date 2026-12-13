/**
 * Before any journey: the start lock, the stored sessions, and the leftovers
 * of an earlier run. The journeys depend on this project. A refused start
 * ends the run here; a lost session only skips that account's journey.
 */
import { test } from '../support/fixtures'
import { AppApi, STALE_AFTER_MS, removeAll, runtimeConfig } from '../support/app'
import * as dav from '../support/dav'
import { OWN_PREFIX, type AccountKey } from '../support/env'
import { LiveStop, RUN_ANNOTATION, classifyError } from '../support/results'

/** The folders of a test cloud the suite works in. */
const CLOUD_FOLDERS = ['qa-out', 'qa-fixtures']

test.describe('Start', () => {
  test('RUN-01 the address is allowed and the installation answers', async ({ live, check }) => {
    await check('RUN-01', {}, async () => {
      // `live` already refused an address or an account list that is not allowed.
      const config = await runtimeConfig(live)
      test.info().annotations.push({
        type: RUN_ANNOTATION,
        description: JSON.stringify({ version: config.build?.version ?? null }),
      })
    })
  })

  for (const [id, key] of [
    ['RUN-02', 'core'],
    ['RUN-03', 'connect'],
  ] as [string, AccountKey][]) {
    test(`${id} the stored session of the ${key} account is valid and on the list`, async ({
      sessions,
      check,
    }) => {
      await check(id, {}, async () => {
        // Renews the session, compares its account with the list and writes
        // the session file again.
        await sessions.get(key)
      })
    })
  }

  test('RUN-04 leftovers of an earlier run are deleted', async ({ live, sessions, check }) => {
    // One request per leftover; a crashed run can leave a few dozen.
    test.setTimeout(180_000)
    // Soft: a leftover that cannot be deleted is reported, but it does not
    // keep the journeys from running. RUN-02 and RUN-03 are the lock.
    await check('RUN-04', { soft: true }, async () => {
      const failures: string[] = []
      for (const key of Object.keys(live.accounts) as AccountKey[]) {
        let app: AppApi
        try {
          app = new AppApi(live, await sessions.get(key))
        } catch (error) {
          // RUN-02 / RUN-03 already reported a missing session.
          if (classifyError(error).state === 'skipped') continue
          throw error
        }
        failures.push(...(await app.sweepLeftovers()))
      }

      const now = Date.now()
      for (const cloud of live.clouds) {
        const files = { url: cloud.webdavUrl, user: cloud.user, password: cloud.appPassword }
        // A cloud that is down is reported by its own checks, not here.
        if ((await dav.probe(files)) !== 'ok') continue
        const removals: [string, () => Promise<void>][] = []
        for (const folder of CLOUD_FOLDERS) {
          for (const entry of await dav.list(files, folder).catch(() => [])) {
            // Only what carries the suite's mark: a planted document, or the
            // folder of a run with what the installation stored in it.
            const own = entry.name.startsWith(OWN_PREFIX)
            const stale = entry.modified !== null && now - entry.modified.getTime() > STALE_AFTER_MS
            if (own && stale) {
              removals.push([
                `${cloud.key} ${folder}`,
                () => dav.remove(files, `${folder}/${entry.name}`),
              ])
            }
          }
        }
        failures.push(...(await removeAll(removals)))
      }

      if (failures.length > 0) {
        throw new LiveStop('fail', 'cleanup_failed', failures.join('; '))
      }
    })
  })
})
