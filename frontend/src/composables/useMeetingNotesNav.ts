import type { Component } from 'vue'
import { LanguageIcon } from '@heroicons/vue/24/outline'

interface MeetingNotesNavEntry {
  key: string
  path: string
  label: string
  icon: Component
}

/**
 * The Operate entry for the OpenTalk meeting-notes plugin page, in a module
 * of its own like the capacity entry, so the nav builder does not grow with it.
 */
export function meetingNotesNavEntries(label: string): MeetingNotesNavEntry[] {
  return [
    {
      key: 'admin-meeting-notes',
      path: '/admin/plugins/synascriber',
      label,
      icon: LanguageIcon,
    },
  ]
}
