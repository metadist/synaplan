/**
 * Which addresses the markup of an answer may hold.
 *
 * A model writes the text, and it may have read a mail, a web page or a file
 * before. A picture, a style or a drawing is loaded as soon as the answer is
 * shown, without a click, and its address can carry what was read. So showing
 * an answer loads nothing but files of this app. A link is another matter: the
 * reader opens it.
 */

/**
 * URI schemes that must never be rendered as clickable links.
 *
 * `data:` is the main offender: AI models like to offer "downloads" via
 * `data:` URIs (e.g. a fake "DOCX herunterladen" button) that produce broken
 * files containing raw text instead of the real format. The other schemes are
 * blocked as a defense-in-depth measure against script execution.
 */
const UNSAFE_LINK_SCHEMES = ['data:', 'javascript:', 'vbscript:', 'file:'] as const

/**
 * Detects links whose scheme is unsafe and should be rendered as plain text.
 *
 * Whitespace and control characters are stripped before the check so that
 * obfuscated values like `da\nta:` cannot bypass the scheme prefix match.
 */
export function isUnsafeLinkHref(href: string): boolean {
  // Strip whitespace plus C0 (\u0000-\u001f), DEL (\u007f) and C1 (\u0080-\u009f)
  // control characters so obfuscated values like `da\u007fta:` cannot bypass the check.
  // eslint-disable-next-line no-control-regex
  const normalized = href.replace(/[\s\u0000-\u001f\u007f-\u009f]/g, '').toLowerCase()
  return UNSAFE_LINK_SCHEMES.some((scheme) => normalized.startsWith(scheme))
}

/**
 * Paths under our own origin that serve file bytes. An image may point at
 * these and nowhere else.
 */
const IMAGE_PATH_PATTERNS: readonly RegExp[] = [
  /^\/api\/v1\/files\/uploads\/./,
  /^\/api\/v1\/files\/\d+\/(?:download|content|thumb)$/,
  /^\/api\/v1\/guest\/files\/[^/]+\/\d+\/download$/,
  /^\/api\/v1\/widget\/[^/]+\/files\/\d+\/download$/,
  /^\/up\/./,
]

/**
 * Decides whether an image source may be rendered as a real `<img>`.
 *
 * Two reasons to be strict. Chat models routinely *fabricate* image embeds:
 * asked for "a picture of a cat" a text-only model emits
 * `![Katze](https://…/cat.jpg)` or `![Katze](sandbox:/cat.png)` pointing at a
 * URL that does not exist, which the browser shows as a broken-image icon.
 * And the text is not always ours: a widget visitor, a shared chat or an
 * imported document can carry `![x](/api/…)`. The browser would fetch that
 * path with the reader's session, so an image may only point at a route that
 * serves file bytes ({@link IMAGE_PATH_PATTERNS}), never at the API at large.
 *
 * Everything else degrades to the alt text. The path is checked after URL
 * normalisation, so `/up/../api/…` and its encoded spellings do not pass.
 *
 * This mirrors the existing conservative `link` policy (which blocks `data:`
 * fake-download links).
 */
export function isTrustedImageSrc(src: string): boolean {
  // eslint-disable-next-line no-control-regex
  const normalized = src.replace(/[\s\u0000-\u001f\u007f-\u009f]/g, '')
  if (normalized === '') {
    return false
  }
  // Unsafe schemes (data:, javascript:, …) are never rendered as images.
  if (isUnsafeLinkHref(normalized)) {
    return false
  }
  // An absolute app path or an absolute http(s) URL. A bare filename
  // ("cat.jpg", "img/cat.png") is the shape a hallucinating model produces,
  // and a protocol-relative URL ("//host/…") is external.
  const isAppPath = normalized.startsWith('/') && !/^\/[/\\]/.test(normalized)
  if (!isAppPath && !/^https?:\/\//i.test(normalized)) {
    return false
  }
  if (typeof window === 'undefined' || !window.location?.origin) {
    return false
  }
  try {
    const url = new URL(normalized, window.location.origin)
    if (url.origin !== window.location.origin) {
      return false
    }
    // Encoded separators and dots survive URL normalisation and are decoded
    // by the server's router, so a path carrying them is not a file path.
    if (/%2f|%5c|%2e|\\/i.test(url.pathname)) {
      return false
    }
    return IMAGE_PATH_PATTERNS.some((pattern) => pattern.test(url.pathname))
  } catch {
    return false
  }
}

/** Attributes a browser follows by itself. */
const LOADING_ATTRIBUTES = new Set(['src', 'srcset', 'poster', 'background'])

/** Attributes of a link, and of SVG elements that take something in from their address. */
const REFERENCES = new Set(['href', 'xlink:href'])

/** SVG elements that show the picture their reference names, as `<img>` does. */
const SVG_PICTURES = new Set(['image', 'feimage'])

/** Attributes that hold CSS: the style, and what SVG lets stand on its own. */
const CSS_ATTRIBUTES = new Set([
  'style',
  'fill',
  'stroke',
  'filter',
  'mask',
  'clip-path',
  'cursor',
  'marker',
  'marker-start',
  'marker-mid',
  'marker-end',
])

/**
 * CSS functions that take no address. Any other one counts as one that does,
 * so a new one of a coming browser is refused until it is listed here.
 */
const PLAIN_CSS_FUNCTIONS = new Set(
  (
    'var calc min max clamp ' +
    'rgb rgba hsl hsla hwb lab lch oklab oklch color color-mix light-dark ' +
    'linear-gradient radial-gradient conic-gradient ' +
    'repeating-linear-gradient repeating-radial-gradient repeating-conic-gradient ' +
    'translate translatex translatey scale scalex scaley rotate skew skewx skewy matrix ' +
    'drop-shadow blur brightness contrast grayscale opacity saturate ' +
    'cubic-bezier steps minmax repeat fit-content'
  ).split(' ')
)

/**
 * Whether a piece of CSS may load something. `url(#…)` points at a part of the
 * same drawing. A backslash can write any name in another way, even with a
 * space before the bracket (`ur\6c (…)`), and neither KaTeX nor Mermaid needs
 * one, so CSS that has one is refused.
 */
function cssMayLoad(css: string): boolean {
  if (css.includes('\\')) {
    return true
  }
  for (const [, name, fragment] of css.matchAll(/([\w-]+)\((\s*["']?#)?/g)) {
    const known = name.toLowerCase()
    if (!PLAIN_CSS_FUNCTIONS.has(known) && !(known === 'url' && fragment !== undefined)) {
      return true
    }
  }
  return false
}

/** An image that is no file of this app gives way to its alt text. */
function replaceUntrustedImage(node: Element): void {
  const alt = node.getAttribute('alt') ?? ''
  if (alt === '') {
    node.remove()
    return
  }
  const fallback = node.ownerDocument.createElement('span')
  fallback.className = 'markdown-img-fallback'
  fallback.textContent = alt
  node.replaceWith(fallback)
}

/**
 * The hook for DOMPurify's `afterSanitizeAttributes`: takes out of an element
 * what a browser would load by showing it. DOMPurify keeps scripts out; an
 * address in a style or a drawing it lets through.
 *
 * Raw HTML reaches the sanitiser without passing the Markdown image renderer,
 * so the image rule is applied here as well.
 */
export function keepFromLoading(node: Element): void {
  const tag = node.nodeName.toLowerCase()
  if (tag === 'img' && !isTrustedImageSrc(node.getAttribute('src') ?? '')) {
    replaceUntrustedImage(node)
    return
  }
  const picture = SVG_PICTURES.has(tag)
  for (const { name, value } of Array.from(node.attributes)) {
    if (picture && REFERENCES.has(name) && !isTrustedImageSrc(value)) {
      node.remove()
      return
    }
    const loads =
      (LOADING_ATTRIBUTES.has(name) && !(tag === 'img' && name === 'src')) ||
      (REFERENCES.has(name) && !picture && tag !== 'a' && !value.trim().startsWith('#')) ||
      (CSS_ATTRIBUTES.has(name) && cssMayLoad(value))
    if (loads) {
      node.removeAttribute(name)
    }
  }
}
