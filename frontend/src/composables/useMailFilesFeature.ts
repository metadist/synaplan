import { getConfigSync } from '@/services/api/httpClient'

/**
 * Mails as files (FILES.MAIL_ENABLED): `.eml` and `.msg` are accepted and
 * their attachments become files of their own.
 */
export function isMailFilesEnabled(): boolean {
  const features = getConfigSync().features as { mailFilesEnabled?: boolean } | undefined
  return features?.mailFilesEnabled === true
}

/**
 * A file picker's accept list, plus `.eml` and `.msg` while mails as files
 * are on. Off, the list is returned unchanged.
 */
export function withMailEndings(accept: string): string {
  return isMailFilesEnabled() ? `${accept},.eml,.msg` : accept
}
