import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import type { ProjectSourceItem } from '@/services/api/projectsApi'

/**
 * Removing files of a project, after a question that says what happens: the
 * person's own file is deleted, one somebody else added only leaves the project.
 */
export function useProjectFileRemoval(files: ProjectFiles) {
  const { t } = useI18n()
  const { confirm, choose } = useDialog()

  function askAboutFile(file: ProjectSourceItem): Promise<boolean> {
    const by = file.addedBy?.name
    return confirm({
      title: t(by ? 'projects.files.takeOutTitle' : 'projects.files.removeTitle'),
      message: by
        ? t('projects.files.takeOutMessage', { file: file.name, name: by })
        : t('projects.files.removeMessage', { name: file.name }),
      confirmText: t(by ? 'projects.files.takeOut' : 'projects.files.remove'),
      cancelText: t('common.cancel'),
      danger: true,
    })
  }

  function askAboutMail(mail: ProjectSourceItem, attachments: number) {
    const by = mail.addedBy?.name
    return choose({
      title: t(by ? 'projects.files.takeOutTitle' : 'projects.files.removeTitle'),
      message: by
        ? t('projects.files.takeOutMailMessage', { name: by, n: attachments }, attachments)
        : t('projects.files.removeMailMessage', attachments),
      confirmText: t(by ? 'projects.files.takeOutMailOnly' : 'projects.files.removeMailOnly'),
      extraText: t(by ? 'projects.files.takeOutMailAll' : 'projects.files.removeMailAll'),
      cancelText: t('common.cancel'),
      danger: false,
    })
  }

  /** Deleting a mail asks whether its attachments go too; keeping them is the default. */
  async function remove(fileId: number): Promise<void> {
    const file = files.files.value.find((f) => f.id === fileId)
    if (!file) return
    const attachments = files.files.value.filter((f) => f.parentId === fileId)
    if (attachments.length === 0) {
      if (await askAboutFile(file)) await files.remove([fileId])
      return
    }
    const picked = await askAboutMail(file, attachments.length)
    if (picked === null) return
    const ids = picked === 'extra' ? [...attachments.map((f) => f.id), fileId] : [fileId]
    await files.remove(ids)
  }

  /**
   * A selection goes after one question, which says what is deleted for good
   * and what only leaves the project; attachments that were not picked stay.
   */
  async function removeMany(fileIds: number[]): Promise<void> {
    if (fileIds.length === 1) return remove(fileIds[0])
    if (fileIds.length === 0) return
    const theirs = files.files.value.filter((f) => fileIds.includes(f.id) && f.addedBy).length
    const own = fileIds.length - theirs
    const ok = await confirm({
      title: t(
        theirs > 0 ? 'projects.files.takeOutManyTitle' : 'projects.files.removeManyTitle',
        fileIds.length
      ),
      message: [
        own > 0 ? t('projects.files.removeManyMessage', own) : '',
        theirs > 0 ? t('projects.files.takeOutManyMessage', theirs) : '',
      ]
        .filter((part) => part !== '')
        .join(' '),
      confirmText: t(theirs > 0 ? 'projects.files.takeOut' : 'projects.files.remove'),
      cancelText: t('common.cancel'),
      danger: true,
    })
    if (ok) await files.remove(fileIds)
  }

  return { remove, removeMany }
}
