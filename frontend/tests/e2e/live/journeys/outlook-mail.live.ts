/**
 * What my tax advisor wrote me, as the `connect` account, from the Microsoft
 * mailbox a person connected once in the browser. The suite plants the mail
 * the question is about just before, with its own access to the mailbox
 * (support/microsoft.ts): in the inbox, dated last week, from a tax advisor,
 * with a random word only in its text. The answer has to name that word and
 * must not be the raw output of the mailbox search.
 *
 * A journey of its own, apart from the calendar: a red here repeats only this
 * one question. The suite deletes the chat and the planted mail for good,
 * whether the check passed or not, and before it plants one, every mail it
 * planted earlier, whatever its age (marked with the category `qa-live`).
 */
import { test, type Own } from '../support/fixtures'
import { eventually } from '../support/app'
import { BROWSER_ZONE, dayAt, plantedWord } from '../support/documents'
import * as microsoft from '../support/microsoft'
import { LiveStop, must } from '../support/results'
import { ask, newChat } from '../support/talk'

/** Microsoft's search finds a new mail within this time, or it is not working. */
const INDEXED_WITHIN_MS = 120_000
const DAY_MS = 24 * 60 * 60 * 1000
/** Microsoft keeps the planted date to the second; this allows for rounding. */
const SAME_TIME_MS = 60_000
/** The heading of the mailbox search's raw output (ConnectedMailboxSearch::format). */
const RAW_SEARCH_OUTPUT = 'Email search results for'

async function preparing<T>(step: () => Promise<T>): Promise<T> {
  try {
    return await step()
  } catch (error) {
    if (error instanceof LiveStop) throw error
    const detail = error instanceof Error ? error.message : String(error)
    throw new LiveStop('blocked', 'prerequisite_failed', `preparing the mail: ${detail}`)
  }
}

/**
 * Put the tax advisor's mail into the inbox and wait until Microsoft's search
 * finds it. It is deleted when the test ends.
 */
async function plant(access: string, word: string, zone: string, own: Own): Promise<void> {
  // A mail of an earlier run would be found too and answer the question.
  for (const id of await microsoft.markedMails(access)) {
    await microsoft.removeMail(access, id)
  }

  // Seven days ago lies in last week by the calendar and within the last
  // seven days, whichever the installation takes "last week" to mean.
  const receivedAt = dayAt(-7, 9, zone)
  const id = await microsoft.plantMail(access, {
    fromName: 'Steuerberater Berger',
    fromAddress: 'kanzlei@steuerberater-berger.example',
    subject: 'Ihre Unterlagen für die Steuererklärung',
    text: [
      'Guten Tag,',
      '',
      `wir haben Ihre Unterlagen für die Steuererklärung erhalten. Ihr Aktenzeichen bei uns lautet ${word.toUpperCase()}. Bitte geben Sie es bei Rückfragen an.`,
      '',
      'Mit freundlichen Grüßen',
      'Ihr Steuerberater',
    ].join('\n'),
    receivedAt,
  })
  own.later(() => microsoft.removeMail(access, id))

  // Microsoft keeps the mail as it was planted, or the question is about a
  // mail that does not exist the way it says.
  const kept = await microsoft.plantedMail(access, id)
  if (!kept.internetMessageId) {
    throw new LiveStop(
      'blocked',
      'prerequisite_failed',
      'Microsoft gave the planted mail no internet message id'
    )
  }
  if (
    kept.isDraft ||
    !/steuerberater/i.test(kept.fromName) ||
    !kept.receivedAt ||
    Math.abs(kept.receivedAt.getTime() - receivedAt.getTime()) > SAME_TIME_MS
  ) {
    throw new LiveStop(
      'blocked',
      'prerequisite_failed',
      'Microsoft did not keep the planted mail as received last week from the tax advisor'
    )
  }
  // Microsoft's search finds it when asked with the sender and the first day,
  // as the installation asks for a person's question about their mail, or
  // the installation could not either. From the day before, whatever zone
  // Microsoft reads the date in.
  const since = new Date(receivedAt.getTime() - DAY_MS).toISOString().slice(0, 10)
  const found = await eventually(
    async () =>
      (await microsoft.searchMail(access, { from: 'Steuerberater', since })).filter(
        (hit) => hit === kept.internetMessageId
      ),
    INDEXED_WITHIN_MS
  )
  if (found.length === 0) {
    throw new LiveStop('blocked', 'target_down', 'Microsoft search does not find the planted mail')
  }
}

test.describe('My mail', () => {
  test('O365-03 what the tax advisor wrote last week is answered from the mail', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(420_000)

    await check('O365-03', { model: true }, async () => {
      // Microsoft down blocks the check; the suite's own access gone skips it.
      const access = await microsoft.accessToken(microsoft.configured(live))
      await microsoft.testConnections(app)
      const zone = (await app.profileTimezone()) ?? BROWSER_ZONE
      const word = plantedWord()
      // Whatever goes wrong on the suite's side before the question is asked
      // blocks the check (its own access refused skips it); it says nothing
      // about the installation.
      await preparing(() => plant(access, word, zone, own))

      const chatId = await newChat(page, own)
      await ask(
        page,
        `${live.marker}: Was hat mir der Steuerberater letzte Woche geschrieben?`,
        150_000
      )
      const answer = (await app.answer(chatId, 1)).text
      must(
        !answer.includes(RAW_SEARCH_OUTPUT),
        'wrong_content',
        'the answer is the raw output of the mailbox search'
      )
      must(
        answer.toLowerCase().includes(word),
        'wrong_content',
        'the answer does not say what the mail says'
      )
    })
  })
})
