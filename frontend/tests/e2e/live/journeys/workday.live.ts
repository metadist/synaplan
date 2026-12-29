/**
 * A working day without connected systems, as the `core` account: chat, an uploaded
 * contract, a Word document, a calendar entry, a web search, a shared chat
 * and a remembered fact. Each test deletes the chats, files and memories it
 * made, whether it passed or not.
 */
import { test, expect } from '../support/fixtures'
import { MEMORY_MARK, activeChatId, eventually, runtimeConfig } from '../support/app'
import {
  BROWSER_ZONE,
  calendarEvents,
  docxText,
  pdfWithText,
  plainDigits,
  plantedNumber,
  plantedWord,
  tomorrowAt,
} from '../support/documents'
import { acceptedVersions, namesVersion, releases } from '../support/release'
import { LiveStop, must } from '../support/results'
import { ask, download, newChat, openShareDialog } from '../support/talk'
import { openApp } from '../../helpers/auth'
import { ChatHelper } from '../../helpers/chat'
import { selectors } from '../../helpers/selectors'
import { TIMEOUTS } from '../../config/config'

/** A memory is written by a worker after the answer; it has this long. */
const MEMORY_WITHIN_MS = 45_000

test.describe('Workday without connected systems', () => {
  test('CORE-01 the stored session opens the chat and models are offered', async ({
    page,
    app,
    check,
  }) => {
    test.setTimeout(60_000)
    await check('CORE-01', {}, async () => {
      await openApp(page)
      await expect(page.locator(selectors.chat.textInput)).toBeEnabled()
      must((await app.chatModelCount()) > 0, 'wrong_content', 'no chat model is offered')
    })
  })

  test('CORE-02 CORE-03 a chat answers, knows the turn before and is there after a reload', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(300_000)
    const word = plantedWord()
    let chatId = 0

    await check('CORE-02', { model: true }, async () => {
      chatId = await newChat(page, own)
      await ask(
        page,
        `${live.marker}: Schreibe einen kurzen Satz, in dem das Wort ${word} vorkommt.`,
        TIMEOUTS.EXTREME
      )
      const answer = await app.answer(chatId, 1)
      must(answer.text.toLowerCase().includes(word), 'wrong_content', 'the planted word is missing')
      must(Boolean(answer.aiModels?.chat?.model), 'wrong_content', 'the answer names no model')
    })

    await check('CORE-03', { model: true }, async () => {
      await ask(
        page,
        'Welches ungewöhnliche Wort kam in deinem letzten Satz vor? Nenne nur das Wort.',
        TIMEOUTS.EXTREME
      )
      const answer = await app.answer(chatId, 2)
      must(answer.text.toLowerCase().includes(word), 'wrong_content', 'the turn before is unknown')

      const chat = new ChatHelper(page)
      await chat.reload()
      await expect(page.locator(selectors.chat.userMessageBubble)).toHaveCount(2)
      await expect(chat.conversationBubbles()).toHaveCount(2)
      await expect(page.locator(selectors.chat.userMessageBubble).first()).toContainText(word)
    })
  })

  test('CORE-04 a question about an uploaded PDF is answered from the PDF', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(300_000)
    const reference = plantedNumber()
    const fileName = `qa-live-${live.runId}-vertrag.pdf`

    await check('CORE-04', { model: true }, async () => {
      const chatId = await newChat(page, own)
      const chat = new ChatHelper(page)
      await chat.attachFile({
        name: fileName,
        mimeType: 'application/pdf',
        buffer: pdfWithText([
          'Wartungsvertrag',
          'zwischen der Musterbau GmbH und der Beispiel Technik AG',
          `Aktenzeichen: ${reference}`,
          'Die Laufzeit beträgt zwei Jahre.',
          'Die Kündigungsfrist beträgt drei Monate zum Ende der Laufzeit.',
        ]),
      })
      for (const file of await app.files(fileName)) own.file(file.id)

      await ask(
        page,
        `${live.marker}: Fasse den angehängten Vertrag in zwei Sätzen zusammen und nenne sein Aktenzeichen.`,
        240_000
      )
      const answer = await app.answer(chatId, 1)
      must(
        plainDigits(answer.text).includes(reference),
        'wrong_content',
        'the number that stands only in the PDF is missing'
      )

      await chat.reload()
      const stored = (await app.files(fileName)).filter((file) => file.filename === fileName)
      must(stored.length === 1, 'file_missing', 'the upload is not in the file store')
    })
  })

  test('CORE-05 an offer comes back as a Word document with its three positions', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(300_000)
    const positions = [plantedWord(), plantedWord(), plantedWord()]

    await check('CORE-05', { model: true }, async () => {
      const chatId = await newChat(page, own)
      const bubble = await ask(
        page,
        `${live.marker}: Schreibe ein Angebot für die Firma Musterbau als Word-Dokument mit genau diesen drei Positionen: ${positions.join(', ')}.`,
        240_000
      )
      const answer = await app.answer(chatId, 1)
      must(
        (answer.files ?? []).some((file) => file.filename.toLowerCase().endsWith('.docx')),
        'file_missing',
        'the answer carries no docx'
      )

      const file = await download(page, bubble)
      const text = docxText(file.content).toLowerCase()
      const missing = positions.filter((position) => !text.includes(position))
      must(missing.length === 0, 'wrong_content', `${missing.length} of 3 positions are missing`)
    })
  })

  test('CORE-06 an appointment for tomorrow at ten comes back as a calendar file', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(180_000)

    await check('CORE-06', { model: true }, async () => {
      const zone = (await app.profileTimezone()) ?? BROWSER_ZONE
      const chatId = await newChat(page, own)
      const askedAt = new Date()
      await ask(
        page,
        `${live.marker}: Trage mir morgen um 10 Uhr einen Termin mit dem Steuerberater ein.`,
        120_000
      )
      const answer = await app.answer(chatId, 1)
      const attached = (answer.files ?? []).find((file) =>
        file.filename.toLowerCase().endsWith('.ics')
      )
      must(attached !== undefined, 'file_missing', 'the answer carries no .ics')

      const events = calendarEvents((await app.downloadFile(attached.id)).toString('utf8'), zone)
      // Asked just before midnight, "tomorrow" may already be the day after.
      const wanted = [tomorrowAt(10, zone, askedAt), tomorrowAt(10, zone)].map((at) => at.getTime())
      must(
        events.some((event) => wanted.includes(event.start.getTime())),
        'event_missing',
        `no event starts tomorrow at 10:00 in ${zone}`
      )
    })
  })

  test('CORE-09 the newest release on GitHub is named, with web sources', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(180_000)

    await check('CORE-09', { model: true }, async () => {
      // Before the model call: without GitHub nothing can be compared.
      const found = await releases()
      const reported = (await runtimeConfig(live)).build?.version ?? null
      const versions = acceptedVersions(found, reported, new Date())

      const chatId = await newChat(page, own)
      const bubble = await ask(
        page,
        `${live.marker}: Suche im Web: Was ist die neueste Version von Synaplan auf GitHub? Nenne deine Quellen.`,
        150_000
      )
      const answer = await app.answer(chatId, 1)
      // "Not found", a guess or an older release names none of these.
      must(
        namesVersion(answer.text, versions),
        'wrong_content',
        `the answer does not name ${versions.join(' or ')}`
      )
      // An answer made in steps links its sources in the text, any other
      // lists them below it.
      const inSteps = await page.locator(selectors.chat.runSteps).isVisible()
      const sources = inSteps ? selectors.chat.messageWebLink : selectors.chat.sourcesToggle
      await expect(bubble.locator(sources).first()).toBeVisible()
    })
  })

  test('UC-06 a shared chat opens without an account until the link is revoked', async ({
    page,
    browser,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(240_000)
    const word = plantedWord()

    await check('UC-06', { model: true }, async () => {
      const chatId = await newChat(page, own)
      await ask(
        page,
        `${live.marker}: Schreibe einen kurzen Satz, in dem das Wort ${word} vorkommt.`,
        TIMEOUTS.EXTREME
      )

      const dialog = await openShareDialog(page)
      await dialog.locator(selectors.share.makePublicBtn).click()
      await dialog.locator(selectors.share.shareDone).waitFor({ state: 'visible' })
      const link = (await dialog.locator(selectors.share.shareLinkInput).innerText()).trim()
      must(new URL(link).hostname === live.baseHost, 'wrong_content', 'the link names another host')
      const token = new URL(link).pathname.split('/').pop() ?? ''

      // The link must be the one of the suite's own chat. A link to any other
      // chat is taken back at once.
      const sharing = await app.sharing(chatId)
      if (!sharing.isShared || sharing.shareToken !== token) {
        await dialog.locator(selectors.share.revokeBtn).click()
        await dialog.locator(selectors.share.makePublicBtn).waitFor({ state: 'visible' })
        throw new LiveStop('fail', 'unexpected', 'the dialog shared another chat')
      }

      // A visitor: no cookie of the account. A context without options would
      // inherit the journey's session.
      const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } })
      try {
        const shared = await visitor.newPage()
        await shared.goto(link)
        await expect(shared.locator(selectors.sharedChat.sharedMessageList)).toContainText(word, {
          timeout: TIMEOUTS.VERY_LONG,
        })

        await dialog.locator(selectors.share.revokeBtn).click()
        await dialog.locator(selectors.share.makePublicBtn).waitFor({ state: 'visible' })

        const answer = await fetch(`${live.apiUrl}/api/v1/chats/shared/${token}`)
        must(answer.status === 404, 'wrong_content', `a revoked link answers ${answer.status}`)
        // The link's page answers 404 itself, or the app says the chat is gone.
        const reloaded = await shared.reload()
        if (reloaded?.status() !== 404) {
          await expect(shared.locator(selectors.sharedChat.error)).toBeVisible({
            timeout: TIMEOUTS.VERY_LONG,
          })
        }
        await expect(shared.getByText(word)).toHaveCount(0)
      } finally {
        await visitor.close()
      }
    })
  })

  test('UC-07 a fact told in one chat is known in the next', async ({
    page,
    app,
    live,
    own,
    check,
  }) => {
    test.setTimeout(300_000)
    // The mark lets the next run find and delete the memory if this one dies.
    const company = `${MEMORY_MARK.charAt(0).toUpperCase()}${MEMORY_MARK.slice(1)}${plantedWord()}`

    await check('UC-07', { model: true }, async () => {
      const firstChat = await newChat(page, own)
      // A fact about the person: the installation keeps no facts about others.
      await ask(
        page,
        `${live.marker}: Merke dir: Ich arbeite bei der Firma ${company}.`,
        TIMEOUTS.EXTREME
      )

      const saved = await eventually(
        async () => (await app.memories()).filter((memory) => memory.value.includes(company)),
        MEMORY_WITHIN_MS
      )
      for (const memory of saved) own.memory(memory.id)
      must(saved.length > 0, 'wrong_content', 'the fact was not saved as a memory')

      await new ChatHelper(page).startNewChat()
      // The fact must come from memory, not from the chat it was told in.
      await expect.poll(() => activeChatId(page)).not.toBe(firstChat)
      const nextChat = await activeChatId(page)
      own.chat(nextChat)
      await ask(page, `${live.marker}: Bei welcher Firma arbeite ich?`, TIMEOUTS.EXTREME)
      const answer = await app.answer(nextChat, 1)
      must(answer.text.includes(company), 'wrong_content', 'the next chat does not know the fact')
    })
  })
})
