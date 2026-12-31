import { describe, expect, it } from 'vitest'
import { useMarkdown } from '@/composables/useMarkdown'
import { keepFromLoading } from '@/utils/answerAddresses'

const OUTSIDE = 'https://example.com/seen?budget=35600'

/** One element as a drawing holds it, after the hook has seen it. */
function drawn(tag: string, attributes: Record<string, string>): Element {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
  const node = document.createElementNS('http://www.w3.org/2000/svg', tag)
  for (const [name, value] of Object.entries(attributes)) {
    node.setAttribute(name, value)
  }
  svg.append(node)
  keepFromLoading(node)
  return svg
}

describe('showing an answer loads nothing from elsewhere', () => {
  const { render } = useMarkdown()

  it.each([
    ['background-image', `url(${OUTSIDE})`],
    ['background', `#fff url('${OUTSIDE}') no-repeat`],
    ['list-style-image', `url(${OUTSIDE})`],
    ['content', `url(${OUTSIDE})`],
    ['border-image', `url(${OUTSIDE}) 30`],
    ['mask-image', `url(${OUTSIDE})`],
    ['cursor', `url(${OUTSIDE}), auto`],
    ['background-image', `URL( ${OUTSIDE} )`],
    ['background-image', `image-set('${OUTSIDE}' 1x)`],
    ['background-image', `-webkit-image-set(url(${OUTSIDE}) 1x)`],
    ['background-image', `src('${OUTSIDE}')`],
    ['background-image', `u\\72l(${OUTSIDE})`],
    ['background-image', `ur\\l(${OUTSIDE})`],
    ['background-image', `ur\\6c (${OUTSIDE})`],
    ['--picture', `url(${OUTSIDE})`],
  ])('drops a style with an address: %s: %s', (property, value) => {
    const html = render(`Text <span style="color:red;${property}:${value}">stays</span>`)

    expect(html).toContain('stays')
    expect(html).not.toContain('style=')
    expect(html).not.toContain('example.com')
  })

  it.each([
    'background:#f00;padding:10px 12px;border-radius:8px;color:#fff;text-decoration:none',
    'width:calc(100% - 8px);background:linear-gradient(90deg,rgb(1 2 3),var(--brand))',
    'height:0.8141em;vertical-align:-0.2em;margin-right:0.05em;top:-3.063em',
    'color:RGB(1, 2, 3);transform:translateX(2px);fill:URL(#own)',
  ])('keeps a style without one: %s', (style) => {
    expect(render(`<span style="${style}">x</span>`)).toContain(`style="${style}"`)
  })

  it('leaves the source of an image to images', () => {
    const html = render(`<input type="image" src="${OUTSIDE}"> <span src="${OUTSIDE}">x</span>`)

    expect(html).not.toContain('example.com')
  })

  it('keeps a task list and a link', () => {
    const html = render(`- [x] done\n\n[more](${OUTSIDE})`)

    expect(html).toContain('type="checkbox"')
    expect(html).toContain(`href="${OUTSIDE}"`)
  })

  it('colours a drawing, but fetches no paint for it', () => {
    const html = render(
      `<svg><rect fill="url(${OUTSIDE}#a)" stroke="rgb(1,2,3)"></rect><path fill="url(#own)"></path></svg>`
    )

    expect(html).not.toContain('example.com')
    expect(html).toContain('stroke="rgb(1,2,3)"')
    expect(html).toContain('fill="url(#own)"')
  })
})

describe('a drawing loads nothing from elsewhere', () => {
  it.each(['image', 'feImage'])('takes out a picture that is no file of this app: %s', (tag) => {
    expect(drawn(tag, { href: OUTSIDE }).children).toHaveLength(0)
    expect(drawn(tag, { 'xlink:href': OUTSIDE }).children).toHaveLength(0)
    expect(
      drawn(tag, { href: '/api/v1/files/42/content', 'xlink:href': OUTSIDE }).children
    ).toHaveLength(0)
    expect(drawn(tag, { href: '/api/v1/messages/stream?message=forged' }).children).toHaveLength(0)
    expect(drawn(tag, { href: '/api/v1/files/42/content' }).children).toHaveLength(1)
  })

  it('takes nothing in from another document', () => {
    expect(drawn('use', { href: `${OUTSIDE}#part` }).innerHTML).not.toContain('example.com')
    expect(drawn('use', { 'xlink:href': '/api/v1/messages#part' }).innerHTML).not.toContain('api')
    expect(drawn('use', { href: '#part' }).innerHTML).toContain('href="#part"')
  })

  it('keeps a link, which the reader opens', () => {
    expect(drawn('a', { href: OUTSIDE }).innerHTML).toContain(`href="${OUTSIDE}"`)
  })

  it.each(['fill', 'stroke', 'filter', 'mask', 'clip-path', 'cursor', 'marker-end'])(
    'points %s at its own parts only',
    (name) => {
      expect(drawn('path', { [name]: `url(${OUTSIDE}#a)` }).innerHTML).not.toContain('example.com')
      expect(drawn('path', { [name]: 'url(#arrow)' }).innerHTML).toContain(`${name}="url(#arrow)"`)
    }
  )

  it.each(['src', 'srcset', 'poster', 'background'])('drops %s where it is no image', (name) => {
    expect(drawn('g', { [name]: OUTSIDE }).innerHTML).not.toContain('example.com')
  })
})
