/**
 * The "@" somebody is typing at the end of a message. In a chat several
 * people write in, it calls the AI or a person; everywhere it finds a file.
 */
const OPEN_MENTION = /(?:^|\s)@(\S*)$/

/** What the AI is called by, as the server knows it (`ProjectChatAddressing::HANDLES`). */
export const AI_HANDLES = ['ai', 'ki', 'ia', 'yz', 'synaplan'] as const

const AI_HANDLE = new RegExp(`@(?:${AI_HANDLES.join('|')})`, 'i')

/**
 * Whether the message could name the AI. Only the server decides that, and it
 * looks closer: quotes and code do not count there. Where this says no, it says no.
 * "@Ki Nguyen" is a person of the chat, when `names` has that name.
 */
export function mayNameAi(text: string, names: string[] = []): boolean {
  const people = names.filter((name) => name !== '' && !isAiHandle(name))
  return AI_HANDLE.test(people.reduce((rest, name) => rest.replaceAll(`@${name}`, ' '), text))
}

/** What stands behind that "@"; null when the message does not end with one. */
export function openMention(text: string): string | null {
  return text.match(OPEN_MENTION)?.[1] ?? null
}

/** The message without it: a file is attached, not written. */
export function withoutMention(text: string): string {
  return text.replace(OPEN_MENTION, '').trimEnd()
}

/** The message with the whole handle in its place, ready to write on. */
export function withHandle(text: string, handle: string): string {
  return text.replace(/@\S*$/, () => `@${handle} `)
}

/** The AI is called already, with or without a comma behind it: there is nothing left to pick. */
export function isAiHandle(query: string): boolean {
  return (AI_HANDLES as readonly string[]).includes(query.toLowerCase().replace(/\p{P}+$/u, ''))
}
