/**
 * Filing a document in my Dropbox, as the `connect` account. A person made
 * the connection once in the browser (Dropbox's sign-in stops bots); the
 * suite tests it, asks for a list of furniture stores in Köln as a Word
 * document in the Dropbox, and looks for the new file with its own access to
 * that Dropbox (support/dropbox.ts): what counts is what the Dropbox holds.
 *
 * The suite never changes the connection. It deletes the chat and every file
 * that appeared in the connection's folder during the check, whether it
 * passed or not. The installation names the file, so a file that arrives
 * only after the test ended carries no mark of the suite and stays.
 */
import { test } from '../support/fixtures'
import { eventually, type ConnectionRow } from '../support/app'
import { colognePostalCodes, docxText } from '../support/documents'
import * as dropbox from '../support/dropbox'
import type { DropboxTarget, LiveEnv } from '../support/env'
import { LiveStop, must } from '../support/results'
import { allow, ask, newChat } from '../support/talk'

/** A delivery to the Dropbox is there within this time after the answer ended or asked for permission. */
const DELIVERED_WITHIN_MS = 30_000
/** Where the installation files when the connection names no folder. */
const DEFAULT_FOLDER = 'Synaplan'
/** A list is more than one or two shops; an apology names none. */
const ADDRESSES_IN_COLOGNE = 3

function configured(live: LiveEnv): DropboxTarget {
  if (!live.dropbox) {
    throw new LiveStop('skipped', 'not_configured', 'no Dropbox access is configured')
  }
  return live.dropbox
}

/** The folder as the installation reads it from the connection. */
function folderOf(connection: ConnectionRow): string {
  const folder = connection.config?.folder
  const trimmed = typeof folder === 'string' ? folder.replace(/^[\s/]+|[\s/]+$/g, '') : ''
  return trimmed === '' ? DEFAULT_FOLDER : trimmed
}

test.describe('Filing in my Dropbox', () => {
  test('DBX-01 DBX-02 a list of furniture stores in Köln lands in the Dropbox as a Word document', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(360_000)
    let token: string | null = null
    let folders: string[] = []

    // The suite asks Dropbox itself first: Dropbox down blocks the check, the
    // suite's own access gone skips it; neither fails the installation.
    await check('DBX-01', {}, async () => {
      const access = await dropbox.accessToken(configured(live))
      // The suite can see into the Dropbox, or DBX-02 could not judge anything.
      await dropbox.files(access)
      const connections = (await app.connections()).filter(
        (connection) => connection.type === 'dropbox'
      )
      if (connections.length === 0) {
        throw new LiveStop('blocked', 'reauth_required', 'the account has no Dropbox connection')
      }
      for (const connection of connections) {
        const tested = await app.testConnection(connection.id)
        if (tested.status === 'reauth_required') {
          throw new LiveStop('blocked', 'reauth_required', 'a person has to connect Dropbox again')
        }
        must(tested.status === 'connected', 'wrong_content', `the connection is ${tested.status}`)
      }
      token = access
      folders = connections.map(folderOf)
    })

    await check('DBX-02', { model: true }, async () => {
      const access = token
      if (!access) throw new LiveStop('blocked', 'prerequisite_failed', 'no Dropbox access')
      const before = new Set((await dropbox.files(access)).map((file) => file.key))
      const fresh = async (): Promise<dropbox.DropboxFile[]> =>
        (await dropbox.files(access)).filter(
          (file) => !before.has(file.key) && dropbox.inFolder(file, folders)
        )
      // Also what arrived by the end of the test after a check that ran out of time.
      own.later(async () => {
        for (const file of await fresh()) await dropbox.remove(access, file)
      })

      await newChat(page, own)
      const bubble = await ask(
        page,
        `${live.marker}: Erstelle mir eine Liste von Möbelhändlern in Köln mit Adresse und lege sie als Word-Dokument in meine Dropbox.`,
        240_000
      )

      const documents = await eventually(async () => {
        await allow(app, bubble, 'save_to_folder')
        return (await fresh()).filter((file) => file.name.toLowerCase().endsWith('.docx'))
      }, DELIVERED_WITHIN_MS)
      if (documents.length === 0) {
        must(
          (await fresh()).length > 0,
          'file_missing',
          'no new file in the folder of the connection'
        )
        must(false, 'wrong_content', 'the new file is no Word document')
      }
      must(
        documents.every((file) => file.size > 0),
        'wrong_content',
        'the Word document is empty'
      )
      // The list itself: postal codes of Köln come from the shops' addresses,
      // not from the sentence. Until the suite's refresh token carries
      // files.content.read, the download is refused and DBX-02 ends as
      // `skipped: access_expired` after the checks above, never as a pass.
      for (const file of documents) {
        const text = docxText(await dropbox.download(access, file))
        must(
          colognePostalCodes(text) >= ADDRESSES_IN_COLOGNE,
          'wrong_content',
          `the Word document names fewer than ${ADDRESSES_IN_COLOGNE} addresses in Köln`
        )
      }
    })
  })
})
