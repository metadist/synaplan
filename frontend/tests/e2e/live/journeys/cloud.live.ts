/**
 * Working with my own cloud, as the `connect` account, once per configured test cloud:
 * connect it, list a folder, read a document, store a file there and enter an
 * appointment. The suite plants its document over WebDAV and looks for the
 * result over WebDAV and CalDAV itself: what counts is what the cloud holds.
 *
 * Every test connects the cloud anew and removes the connection, the planted
 * document and the run's folder with whatever the installation stored in it,
 * whether it passed or not.
 */
import { test, expect, type Own } from '../support/fixtures'
import { connectionName, eventually, type AppApi } from '../support/app'
import * as dav from '../support/dav'
import {
  BROWSER_ZONE,
  calendarEvents,
  fileText,
  pdfWithText,
  plainDigits,
  plantedNumber,
  plantedWord,
  tomorrowAt,
} from '../support/documents'
import { OWN_PREFIX, type CloudTarget, type LiveEnv } from '../support/env'
import { LiveStop, must } from '../support/results'
import { ask, newChat } from '../support/talk'
import { selectors } from '../../helpers/selectors'

/** Where the suite plants what the installation reads. */
const FIXTURES = 'qa-fixtures'
/**
 * Where the installation stores what it is asked to file: a folder of this
 * run alone, so everything in it is the suite's to delete.
 */
function outFolder(live: LiveEnv): string {
  return `qa-out/${OWN_PREFIX}-${live.runId}`
}
/** A delivery to the cloud is there within this time after the answer ended. */
const DELIVERED_WITHIN_MS = 30_000
const HOUR_MS = 60 * 60 * 1000

const TARGETS = [
  { key: 'opencloud', id: 'OC', name: 'OpenCloud' },
  { key: 'nextcloud', id: 'NC', name: 'Nextcloud' },
] as const

function configured(live: LiveEnv, key: CloudTarget['key']): CloudTarget {
  const cloud = live.clouds.find((entry) => entry.key === key)
  if (!cloud) {
    throw new LiveStop('skipped', 'not_configured', `no ${key} test cloud is configured`)
  }
  return cloud
}

function filesOf(cloud: CloudTarget): dav.DavAccess {
  return { url: cloud.webdavUrl, user: cloud.user, password: cloud.appPassword }
}

/**
 * Connect the cloud in the installation and test the connection. The suite
 * asks the cloud itself first: a cloud that is down blocks the check, one
 * that refuses the suite's app password skips it (a person renews it on the
 * runner's box); neither fails the installation.
 */
async function connect(
  app: AppApi,
  own: Own,
  live: LiveEnv,
  cloud: CloudTarget,
  kind: 'folder' | 'calendar',
  access: dav.DavAccess
): Promise<void> {
  const state = await dav.probe(access)
  if (state === 'down') throw new LiveStop('blocked', 'target_down', `${cloud.key} does not answer`)
  if (state === 'refused') {
    throw new LiveStop('skipped', 'access_expired', `${cloud.key} refuses the app password`)
  }

  const connection = await app.createConnection({
    name: connectionName(cloud.key, kind),
    type: kind === 'folder' ? 'webdav' : 'caldav',
    secret: cloud.appPassword,
    config: {
      base_url: access.url,
      username: cloud.user,
      ...(kind === 'folder' ? { folder: outFolder(live), on_conflict: 'rename' } : {}),
    },
  })
  own.later(() => app.deleteConnection(connection.id))
  if (kind === 'folder') own.later(() => dav.remove(access, outFolder(live)))
  const tested = await app.testConnection(connection.id)
  must(tested.status === 'connected', 'wrong_content', `the connection is ${tested.status}`)
}

/** Put a one-page PDF into the fixtures folder and register it for deletion. */
async function plant(own: Own, files: dav.DavAccess, name: string, lines: string[]): Promise<void> {
  await dav.ensureFolder(files, FIXTURES)
  await dav.put(files, `${FIXTURES}/${name}`, pdfWithText(lines), 'application/pdf')
  own.later(() => dav.remove(files, `${FIXTURES}/${name}`))
}

for (const target of TARGETS) {
  test.describe(`Working with my own ${target.name}`, () => {
    test(`${target.id}-01 the cloud connects and its test says connected`, async ({
      app,
      live,
      own,
      check,
    }) => {
      test.setTimeout(30_000)
      await check(`${target.id}-01`, {}, async () => {
        const cloud = configured(live, target.key)
        await connect(app, own, live, cloud, 'folder', filesOf(cloud))
      })
    })

    test(`${target.id}-02 a folder of the cloud is listed with the planted document`, async ({
      page,
      app,
      live,
      own,
      check,
    }) => {
      test.setTimeout(180_000)
      const word = plantedWord()

      await check(`${target.id}-02`, { model: true }, async () => {
        const cloud = configured(live, target.key)
        await connect(app, own, live, cloud, 'folder', filesOf(cloud))
        await plant(own, filesOf(cloud), `qa-live-${live.runId}-${word}.pdf`, ['Notiz', word])

        const chatId = await newChat(page, own)
        const bubble = await ask(
          page,
          `${live.marker}: Welche Dateien liegen im Ordner ${FIXTURES} meiner ${target.name}?`,
          150_000
        )
        await expect(bubble.locator(selectors.multitask.folderReadCard('listed'))).toBeVisible()
        const answer = await app.answer(chatId, 1)
        must(answer.text.toLowerCase().includes(word), 'wrong_content', 'the document is not named')
      })
    })

    test(`${target.id}-03 ${target.id}-04 a document of the cloud is summarized and the summary stored there`, async ({
      page,
      app,
      live,
      own,
      check,
    }) => {
      test.setTimeout(600_000)
      const projectNumber = plantedNumber()
      const document = `qa-live-${live.runId}-bericht.pdf`
      let files: dav.DavAccess | null = null

      // A red -03 ends the test, and the results file shows -04 as
      // `blocked: prerequisite_failed`. A summary without the number can only
      // be stored without it: -04 would turn red for the fault -03 already
      // shows, and a repeat would pay for a model call that proves nothing.
      await check(`${target.id}-03`, { model: true }, async () => {
        const cloud = configured(live, target.key)
        files = filesOf(cloud)
        await connect(app, own, live, cloud, 'folder', files)
        await plant(own, files, document, [
          'Quartalsbericht',
          `Projektnummer: ${projectNumber}`,
          'Der Umsatz stieg im dritten Quartal gegenüber dem Vorjahr.',
          'Die Auslieferung der Anlage ist für das nächste Quartal geplant.',
        ])

        const chatId = await newChat(page, own)
        const bubble = await ask(
          page,
          `${live.marker}: Öffne das Dokument ${document} aus dem Ordner ${FIXTURES} meiner ${target.name} und fasse es zusammen. Nenne die Projektnummer.`,
          240_000
        )
        await expect(bubble.locator(selectors.multitask.folderReadCard('read'))).toBeVisible()
        const answer = await app.answer(chatId, 1)
        must(
          plainDigits(answer.text).includes(projectNumber),
          'wrong_content',
          'the number that stands only in the document is missing'
        )
      })
      await check(`${target.id}-04`, { model: true }, async () => {
        const cloudFiles = files
        if (!cloudFiles) throw new LiveStop('blocked', 'prerequisite_failed', 'no answer to store')
        const out = outFolder(live)
        const before = new Set((await dav.list(cloudFiles, out)).map((entry) => entry.name))
        // The format is named, so the app has no free choice: a PDF, which the
        // suite cannot read, is then a wrong result rather than another taste.
        await ask(
          page,
          `Lege diese Zusammenfassung als Word-Datei in meine ${target.name}.`,
          240_000
        )

        // The run's folder is removed with the connection, and what is in it.
        const stored = await eventually(
          async () =>
            (await dav.list(cloudFiles, out)).filter(
              (entry) => !entry.isFolder && !before.has(entry.name)
            ),
          DELIVERED_WITHIN_MS
        )
        must(stored.length > 0, 'file_missing', 'no new file in the folder of the connection')
        // The summary is what was asked for, not any file: the number stands
        // only in the planted document, so a file without it (an apology, an
        // empty document) is the wrong one.
        for (const entry of stored) {
          const text = fileText(entry.name, await dav.read(cloudFiles, `${out}/${entry.name}`))
          must(text !== null, 'wrong_content', `the suite cannot read the stored ${entry.name}`)
          must(
            plainDigits(text).includes(projectNumber),
            'wrong_content',
            'the stored file lacks the number that stands only in the document'
          )
        }
      })
    })
  })
}

test.describe('Working with my own Nextcloud', () => {
  test('NC-05 an appointment for tomorrow at ten is in the Nextcloud calendar', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(180_000)
    const word = plantedWord()

    await check('NC-05', { model: true }, async () => {
      const cloud = configured(live, 'nextcloud')
      if (!cloud.caldavUrl) {
        throw new LiveStop('skipped', 'not_configured', 'LIVE_NEXTCLOUD_CALDAV_URL is not set')
      }
      const calendar = { url: cloud.caldavUrl, user: cloud.user, password: cloud.appPassword }
      await connect(app, own, live, cloud, 'calendar', calendar)
      const zone = (await app.profileTimezone()) ?? BROWSER_ZONE

      await newChat(page, own)
      const askedAt = new Date()
      await ask(
        page,
        `${live.marker}: Trage morgen um 10 Uhr den Termin "Abstimmung ${word}" in meinen Nextcloud-Kalender ein.`,
        150_000
      )

      // Everything the installation entered under the planted word, whenever
      // it starts, so a wrong entry is deleted as well.
      const from = new Date(askedAt.getTime() - 24 * HOUR_MS)
      const to = new Date(askedAt.getTime() + 72 * HOUR_MS)
      const entered = await eventually(
        async () =>
          (await dav.calendarObjects(calendar, from, to)).filter((object) =>
            object.ics.toLowerCase().includes(word)
          ),
        DELIVERED_WITHIN_MS
      )
      for (const object of entered) own.later(() => dav.remove(calendar, object.name))
      must(entered.length > 0, 'event_missing', 'the calendar has no such appointment')

      // Asked just before midnight, "tomorrow" may already be the day after.
      const wanted = [tomorrowAt(10, zone, askedAt), tomorrowAt(10, zone)].map((at) => at.getTime())
      const starts = entered.flatMap((object) => calendarEvents(object.ics, zone))
      must(
        starts.some((event) => wanted.includes(event.start.getTime())),
        'event_missing',
        `the appointment does not start tomorrow at 10:00 in ${zone}`
      )
    })
  })
})
