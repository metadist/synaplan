/**
 * An appointment in my Outlook calendar, as the `connect` account. A person
 * connected the account's Microsoft mailbox once in the browser (Microsoft's
 * sign-in stops bots); the suite tests that connection, asks for an
 * appointment in the Outlook calendar, and looks at the calendar with its own
 * access to the mailbox (support/microsoft.ts): what counts is what the
 * calendar holds.
 *
 * The suite never changes the connection. It deletes the chat and every
 * appointment that appeared around tomorrow during the check, whether it
 * passed or not.
 */
import { test } from '../support/fixtures'
import { eventually, removeAll } from '../support/app'
import { BROWSER_ZONE, tomorrowAt } from '../support/documents'
import * as microsoft from '../support/microsoft'
import { LiveStop, must } from '../support/results'
import { allow, ask, newChat } from '../support/talk'

/** An appointment is in the calendar within this time after the answer ended or asked for permission. */
const DELIVERED_WITHIN_MS = 30_000
const HOUR_MS = 60 * 60 * 1000

test.describe('My Outlook calendar', () => {
  test('O365-01 O365-02 an appointment with the tax advisor lands in the Outlook calendar', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(300_000)
    let token: string | null = null

    // The suite asks Microsoft itself first: Microsoft down blocks the check,
    // the suite's own access gone skips it; neither fails the installation.
    await check('O365-01', {}, async () => {
      const fresh = await microsoft.accessToken(microsoft.configured(live))
      await microsoft.reachMailbox(fresh)
      await microsoft.testConnections(app)
      token = fresh
    })

    await check('O365-02', { model: true }, async () => {
      const access = token
      if (!access) throw new LiveStop('blocked', 'prerequisite_failed', 'no Microsoft access')
      const zone = (await app.profileTimezone()) ?? BROWSER_ZONE
      const askedAt = new Date()
      // Whatever the installation entered around tomorrow, so a wrong entry
      // is deleted as well.
      const from = new Date(askedAt.getTime() - 24 * HOUR_MS)
      const to = new Date(askedAt.getTime() + 72 * HOUR_MS)
      const before = new Set(
        (await microsoft.appointments(access, from, to)).map((entry) => entry.id)
      )
      const fresh = async (): Promise<microsoft.CalendarEntry[]> =>
        (await microsoft.appointments(access, from, to)).filter((entry) => !before.has(entry.id))
      // Also what arrived by the end of the test after a check that ran out of time.
      own.later(async () => {
        const failures = await removeAll(
          (await fresh()).map((entry): [string, () => Promise<void>] => [
            `appointment ${entry.subject}`,
            () => microsoft.removeAppointment(access, entry.id),
          ])
        )
        if (failures.length > 0) throw new Error(failures.join('; '))
      })

      await newChat(page, own)
      const bubble = await ask(
        page,
        `${live.marker}: Trag mir morgen um 10 Uhr einen Termin mit dem Steuerberater in meinen Outlook-Kalender ein.`,
        150_000
      )

      const entered = await eventually(async () => {
        await allow(app, bubble, 'calendar_event')
        return fresh()
      }, DELIVERED_WITHIN_MS)
      must(entered.length > 0, 'event_missing', 'the Outlook calendar has no new appointment')
      // Asked just before midnight, "tomorrow" may already be the day after.
      const wanted = [tomorrowAt(10, zone, askedAt), tomorrowAt(10, zone)].map((at) => at.getTime())
      must(
        entered.some(
          (entry) =>
            entry.start !== null &&
            wanted.includes(entry.start.getTime()) &&
            /steuerberat/i.test(entry.subject)
        ),
        'event_missing',
        `no appointment with the tax advisor starts tomorrow at 10:00 in ${zone}`
      )
    })
  })
})
