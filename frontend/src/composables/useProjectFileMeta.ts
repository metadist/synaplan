import { computed, type ComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { mailSender, mailSentAt } from '@/utils/projectFiles'

interface FileOfList {
  file: ProjectSourceItem
  /** The sender of the mail this file was attached to. */
  mailFrom?: string | null
  /** When the mail this file was attached to was sent, as its head says. */
  mailDate?: string | null
}

/** What a file is called in the list of a project, and the line under it. */
export function useProjectFileMeta(props: FileOfList): {
  title: ComputedRef<string>
  metaLine: ComputedRef<string>
} {
  const { t, locale } = useI18n()

  /** A mail is named by its sender and subject; every other file by its name. */
  const title = computed(() => {
    const mail = props.file.mail
    if (!mail?.subject) return props.file.name
    const sender = mailSender(mail.from)
    return sender ? `${sender}: ${mail.subject}` : mail.subject
  })

  /** A mail and its attachments carry the day the mail was sent, not the day it arrived here. */
  const dateLabel = computed(() => {
    const sent = mailSentAt(props.file.mail?.date ?? props.mailDate)
    const date = sent ?? new Date(props.file.createdAt * 1000)
    const sameYear = date.getFullYear() === new Date().getFullYear()
    return date.toLocaleDateString(locale.value, {
      day: 'numeric',
      month: 'short',
      ...(sameYear ? {} : { year: 'numeric' }),
    })
  })

  /** Where the file came from, in the page's words; an upload needs none. */
  const originLabel = computed(() => {
    if (props.file.origin === 'made') return t('projects.files.madeInChat')
    if (props.file.origin === 'chat') return t('projects.files.fromChat')
    if (props.file.origin === 'mail') {
      const sender = mailSender(props.mailFrom)
      return sender
        ? t('projects.files.fromMailOf', { name: sender })
        : t('projects.files.fromMail')
    }
    return ''
  })

  const metaLine = computed(() =>
    [
      dateLabel.value,
      props.file.addedBy ? t('projects.files.addedBy', { name: props.file.addedBy.name }) : '',
      originLabel.value,
      props.file.attachments > 0 ? t('projects.files.attachments', props.file.attachments) : '',
    ]
      .filter((part) => part !== '')
      .join(' · ')
  )

  return { title, metaLine }
}
