import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ProjectMailView from '@/components/projects/ProjectMailView.vue'
import { englishI18n, projectFile } from './fixtures'

function mountMail(text: string, attachments = [projectFile({ id: 9, name: 'Results.pdf' })]) {
  return mount(ProjectMailView, {
    props: { text, attachments },
    global: { plugins: [englishI18n()] },
  })
}

const MAIL = [
  'From: Dr. Weiss <weiss@example.org>',
  'To: anna@example.org',
  'Date: 2026-12-01 09:30',
  'Subject: Your results',
  '',
  'Dear Anna,',
  '',
  'the results are attached.',
].join('\n')

describe('ProjectMailView', () => {
  it('shows the headers, the attachments as chips and the text', async () => {
    const wrapper = mountMail(MAIL)
    const head = wrapper.find('[data-testid="list-project-mail-head"]').text()
    expect(head).toContain('From')
    expect(head).toContain('Dr. Weiss <weiss@example.org>')
    expect(head).toContain('Subject')
    expect(head).toContain('Your results')

    const body = wrapper.find('[data-testid="text-project-mail-body"]').text()
    expect(body).toBe('Dear Anna,\n\nthe results are attached.')

    const chip = wrapper.find('[data-testid="btn-project-mail-attachment"]')
    expect(chip.text()).toBe('Results.pdf')
    await chip.trigger('click')
    expect(wrapper.emitted('open')).toEqual([[9]])
  })

  it('never turns a mail’s markup into elements', () => {
    const wrapper = mountMail(
      'From: <img src=x onerror=alert(1)>\nSubject: <b>Hi</b>\n\n<script>alert(1)</script><a href="https://example.org">x</a>',
      []
    )
    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.find('script').exists()).toBe(false)
    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.find('b').exists()).toBe(false)
    expect(wrapper.find('[data-testid="text-project-mail-body"]').text()).toContain(
      '<script>alert(1)</script>'
    )
    expect(wrapper.find('[data-testid="list-project-mail-attachments"]').exists()).toBe(false)
  })

  it('shows the date in the reader’s own time, not in UTC', () => {
    const wrapper = mountMail(MAIL.replace('Date: 2026-12-01 09:30', 'Date: 2026-12-01 09:30 UTC'))
    const local = new Date(Date.UTC(2026, 11, 1, 9, 30)).toLocaleString('en', {
      dateStyle: 'medium',
      timeStyle: 'short',
    })
    const head = wrapper.find('[data-testid="list-project-mail-head"]').text()
    expect(head).toContain(local)
    expect(head).not.toContain('UTC')
  })

  it('shows a date it cannot read as the mail wrote it', () => {
    const head = mountMail(MAIL).find('[data-testid="list-project-mail-head"]').text()
    expect(head).toContain('2026-12-01 09:30')
  })

  it('shows a text without headers whole', () => {
    const wrapper = mountMail('Just a note\n\nwith two parts', [])
    expect(wrapper.find('[data-testid="text-project-mail-body"]').text()).toBe(
      'Just a note\n\nwith two parts'
    )
  })
})
