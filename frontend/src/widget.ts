/**
 * Synaplan Chat Widget - ES Module
 *
 * Single entry point with dynamic imports for optimal loading.
 * API URL detection works from both entry point and code-split chunks.
 *
 * Usage:
 * <script type="module">
 *   import SynaplanWidget from 'https://app.synaplan.com/widget.js'
 *   SynaplanWidget.init({
 *     widgetId: 'wdg_abc123',
 *     position: 'bottom-right',
 *     primaryColor: '#007bff',
 *     lazy: true,
 *     vueUrl: undefined
 *   })
 * </script>
 */

import type { App } from 'vue'
import { detectApiUrl } from './widget-utils'
import { adaptStylesForShadowDom } from './utils/widgetShadowStyles'

interface WidgetRealtimeConfig {
  /** Master kill-switch echoed by the backend. Defaults to true. */
  enabled: boolean
  /** Empty string ⇒ derive from `apiUrl` (recommended). */
  wsUrl: string
}

interface WidgetConfig {
  widgetId: string
  position?: 'bottom-left' | 'bottom-right' | 'top-left' | 'top-right'
  primaryColor?: string
  iconColor?: string
  buttonIcon?: 'chat' | 'headset' | 'help' | 'robot' | 'message' | 'support' | string
  buttonIconUrl?: string
  defaultTheme?: 'light' | 'dark' | 'oled'
  autoOpen?: boolean
  autoMessage?: string
  apiUrl?: string
  messageLimit?: number
  maxFileSize?: number
  widgetTitle?: string
  // Header tagline below the title. Four states are meaningful, matching
  // what the public widget config endpoint can return for the field:
  //   undefined / null → fall back to the i18n default
  //                      ("We typically reply in minutes")
  //   ''               → hide the line entirely (operator opted out)
  //   string           → render verbatim (operator-provided copy, not translated)
  // Backend sanitizer stores absence/null as `null`, so the type must accept it.
  widgetSubtitle?: string | null
  // Display name shown next to AI message timestamps ("AI Assistant · 03:58 PM").
  // undefined / null = use the i18n default; non-empty string = render verbatim.
  // Empty string collapses to default — the timestamp line always needs a label.
  aiAssistantName?: string | null
  isPreview?: boolean
  allowedDomains?: string[]
  allowFileUpload?: boolean
  fileUploadLimit?: number
  lazy?: boolean
  // Vue is bundled into widget.js. undefined/null = use the bundled Vue (no
  // external load); a non-empty string = load Vue from that URL instead.
  vueUrl?: string | null
  fullscreenMode?: boolean
  allowFullscreen?: boolean
  hideButton?: boolean
  detectTheme?: boolean
  externalUserId?: string
  /** `<expiry>.<mac>` made on the embedding site's server; without it the id is ignored. */
  externalUserIdSignature?: string
  privacyPolicyUrl?: string
  disclosureCompany?: string
  sessionMode?: 'browser' | 'user'
  /** Populated from /api/v1/widget/{id}/config — never sent in by callers. */
  realtime?: WidgetRealtimeConfig
  // Server-derived flag (true when widget has a Slack webhook configured AND
  // the operator left the in-widget button enabled). Surfaced via the public
  // /widget/{id}/config endpoint, never the raw Slack URL itself.
  humanHandoffEnabled?: boolean
  // White-label attribution (Epic 4.5), derived from the backend's global
  // branding config and surfaced via /widget/{id}/config. Defaults reproduce
  // the historical "powered by synaplan" footer.
  showPoweredBy?: boolean
  poweredByLabel?: string
  poweredByUrl?: string
}

const DEFAULT_ICON_COLOR = '#ffffff'

class SynaplanWidget {
  private config: WidgetConfig | null = null
  private button: HTMLElement | null = null
  private themeObserver: MutationObserver | null = null
  private app: App | null = null
  private container: HTMLElement | null = null
  private chatLoaded = false
  private chatLoading = false
  private shouldOpenImmediately = false
  private closeEventHandler: (() => void) | null = null
  private stopDropdownPlacement: (() => void) | null = null

  async init(config: WidgetConfig) {
    if (!config.widgetId) {
      console.error('Synaplan Widget: widgetId is required')
      return
    }

    this.config = {
      position: 'bottom-right',
      primaryColor: '#007bff',
      iconColor: '#ffffff',
      buttonIcon: 'chat',
      defaultTheme: 'light',
      autoOpen: false,
      autoMessage: 'Hello! How can I help you today?',
      messageLimit: 50,
      maxFileSize: 10,
      widgetTitle: 'Chat Support',
      isPreview: false,
      allowedDomains: [],
      allowFileUpload: false,
      fileUploadLimit: 3,
      showPoweredBy: true,
      poweredByLabel: 'synaplan',
      poweredByUrl: 'https://www.synaplan.com/',
      lazy: true, // Default to lazy loading
      fullscreenMode: false,
      allowFullscreen: false,
      hideButton: false,
      detectTheme: false,
      ...config,
    }

    const start = async () => {
      if (this.config?.lazy) {
        await this.startLazy()
      } else {
        await this.startEager()
      }
    }

    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', start)
    } else {
      start()
    }
  }

  /**
   * Lazy mode: Show button, load chat on click
   */
  private async startLazy() {
    const configLoaded = await this.loadRemoteConfig()
    if (!configLoaded) {
      return
    }

    if (!this.config?.hideButton) {
      this.createButton()
    }

    if (this.config?.autoOpen) {
      if (this.button) {
        this.button.style.display = 'none'
      }
      this.shouldOpenImmediately = true
      await this.loadChat()
    }
  }

  /**
   * Eager mode: Load chat immediately
   */
  private async startEager() {
    const configLoaded = await this.loadRemoteConfig()
    if (!configLoaded) {
      return
    }

    await this.loadChat()
  }

  private async loadRemoteConfig(): Promise<boolean> {
    if (!this.config || this.config.isPreview) return true

    try {
      const apiUrl = this.config.apiUrl || ''
      const response = await fetch(`${apiUrl}/api/v1/widget/${this.config.widgetId}/config`, {
        headers: {
          'X-Widget-Host': window.location.host,
        },
      })

      if (!response.ok) {
        if (response.status === 404 || response.status === 503) {
          console.debug(`Synaplan Widget: Widget unavailable (${response.status})`)
        } else if (response.status === 403) {
          console.debug('Synaplan Widget: Domain not allowed (403)')
        } else {
          console.warn(`Synaplan Widget: Failed to load config (${response.status})`)
        }
        return false
      }

      const data = await response.json()

      if (data.success && data.config) {
        this.config = {
          ...this.config,
          ...data.config,
          widgetTitle: data.name || this.config.widgetTitle,
          // White-label attribution from the backend's global branding config.
          // Omitted by older backends → keep the defaults set in init().
          ...(data.branding
            ? {
                showPoweredBy: Boolean(data.branding.showPoweredBy ?? true),
                poweredByLabel:
                  typeof data.branding.poweredByLabel === 'string'
                    ? data.branding.poweredByLabel
                    : 'synaplan',
                poweredByUrl:
                  typeof data.branding.poweredByUrl === 'string'
                    ? data.branding.poweredByUrl
                    : 'https://www.synaplan.com/',
              }
            : {}),
          // Fail closed: only dial WebSockets when the backend explicitly says
          // realtime is on. An older backend that omits the `realtime` block
          // can't serve token/WS endpoints, so attempting to connect would
          // just produce console noise (matches ChatWidget's `enabled: false`
          // fallback).
          realtime: data.realtime
            ? {
                enabled: Boolean(data.realtime.enabled ?? false),
                wsUrl: typeof data.realtime.wsUrl === 'string' ? data.realtime.wsUrl : '',
              }
            : { enabled: false, wsUrl: '' },
        }
        return true
      }

      return false
    } catch (error) {
      console.debug('Synaplan Widget: Failed to load config', error)
      return false
    }
  }

  private detectHostTheme(): 'light' | 'dark' | 'oled' {
    if (document.documentElement.classList.contains('theme-oled')) return 'oled'
    return document.documentElement.classList.contains('dark') ? 'dark' : 'light'
  }

  private startThemeObserver() {
    if (this.themeObserver) return

    this.themeObserver = new MutationObserver(() => {
      const theme = this.detectHostTheme()
      window.dispatchEvent(new CustomEvent('synaplan-widget-theme-sync', { detail: { theme } }))
    })

    this.themeObserver.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['class'],
    })
  }

  /**
   * Renders the launcher icon into `target`.
   *
   * A custom icon URL is operator data the backend only prefix-checks
   * (`http(s)://`, `data:image/`), so it must never reach markup: interpolating
   * it into `<img src="...">` let a value like `https://x.png" onerror="…`
   * execute script on every embedding page. Assigning `img.src` keeps the whole
   * value a URL. The built-in icons below are static markup whose only
   * interpolated value is a hex color validated by the backend.
   */
  private renderIcon(target: HTMLElement): void {
    if (this.config?.buttonIcon === 'custom' && this.config?.buttonIconUrl) {
      const icon = document.createElement('img')
      icon.src = this.config.buttonIconUrl
      icon.alt = 'Chat'
      icon.setAttribute('style', 'width: 32px; height: 32px; object-fit: contain;')
      target.replaceChildren(icon)
      return
    }

    target.innerHTML = this.getIconContent()
  }

  private getIconContent(): string {
    const iconColor = this.config?.iconColor || DEFAULT_ICON_COLOR

    const icons: Record<string, string> = {
      chat: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="${iconColor}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
      </svg>`,
      headset: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="${iconColor}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M3 18v-6a9 9 0 0 1 18 0v6"></path>
        <path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z"></path>
      </svg>`,
      help: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="${iconColor}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <circle cx="12" cy="12" r="10"></circle>
        <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
        <line x1="12" y1="17" x2="12.01" y2="17"></line>
      </svg>`,
      robot: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="${iconColor}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="11" width="18" height="10" rx="2"></rect>
        <circle cx="12" cy="5" r="2"></circle>
        <path d="M12 7v4"></path>
        <line x1="8" y1="16" x2="8" y2="16"></line>
        <line x1="16" y1="16" x2="16" y2="16"></line>
      </svg>`,
      message: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="${iconColor}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path>
      </svg>`,
      support: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="${iconColor}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <circle cx="12" cy="12" r="10"></circle>
        <path d="M12 16v-4"></path>
        <path d="M12 8h.01"></path>
      </svg>`,
    }

    const iconType = this.config?.buttonIcon || 'chat'
    return icons[iconType] || icons.chat
  }

  private createButton() {
    if (!this.config) return

    this.button = document.createElement('div')
    this.button.id = 'synaplan-widget-button'

    const position = this.config.position || 'bottom-right'
    const positions = {
      'bottom-right': 'bottom: 20px; right: 20px;',
      'bottom-left': 'bottom: 20px; left: 20px;',
      'top-right': 'top: 20px; right: 20px;',
      'top-left': 'top: 20px; left: 20px;',
    }

    this.button.setAttribute(
      'style',
      `
      position: fixed;
      ${positions[position]}
      z-index: 999999;
      width: 60px;
      height: 60px;
      border-radius: 50%;
      background-color: ${this.config.primaryColor};
      cursor: pointer;
      box-shadow: 0 4px 12px rgba(0,0,0,0.15);
      display: flex;
      align-items: center;
      justify-content: center;
      transition: transform 0.2s, box-shadow 0.2s;
    `
    )

    this.renderIcon(this.button)

    this.button.addEventListener('mouseenter', () => {
      this.button!.style.transform = 'scale(1.1)'
      this.button!.style.boxShadow = '0 6px 20px rgba(0,0,0,0.2)'
    })

    this.button.addEventListener('mouseleave', () => {
      this.button!.style.transform = 'scale(1)'
      this.button!.style.boxShadow = '0 4px 12px rgba(0,0,0,0.15)'
    })

    this.button.addEventListener('click', () => {
      if (this.chatLoaded) {
        // Widget already loaded, just open it
        this.button!.style.display = 'none'
        this.open()
      } else {
        // First click: load and open widget
        this.shouldOpenImmediately = true
        this.loadChat()
      }
    })

    document.body.appendChild(this.button)
  }

  /** Who the embedding site says the visitor is, with the signature its server made. */
  private visitorProps(): { externalUserId?: string; externalUserIdSignature?: string } {
    return {
      externalUserId: this.config?.externalUserId,
      externalUserIdSignature: this.config?.externalUserIdSignature,
    }
  }

  private async loadChat() {
    if (this.chatLoaded || this.chatLoading) return

    this.chatLoading = true

    // Show loading indicator on button
    if (this.button) {
      this.button.innerHTML = `
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="${this.config?.iconColor || DEFAULT_ICON_COLOR}" stroke-width="2">
          <circle cx="12" cy="12" r="10" opacity="0.25"></circle>
          <path d="M12 2 A10 10 0 0 1 22 12" opacity="1">
            <animateTransform attributeName="transform" type="rotate" from="0 12 12" to="360 12 12" dur="1s" repeatCount="indefinite"/>
          </path>
        </svg>
      `
    }

    try {
      // Load Vue.js if needed
      await this.ensureVueLoaded()

      // Dynamically import the chat widget components
      const [{ createApp }, ChatWidget, widgetI18n, widgetStyles, markdownStyles] =
        await Promise.all([
          import('vue'),
          import('./components/widgets/ChatWidget.vue'),
          import('./i18n/widget'),
          import('./style.css?inline'),
          import('./assets/widget-markdown.css?inline'),
        ])

      const language = await widgetI18n.loadWidgetLocale()

      // In lazy mode: hide button but keep it for later
      // In eager mode: remove button completely
      if (this.button) {
        if (this.config?.lazy) {
          this.button.style.display = 'none'
        } else {
          this.button.remove()
          this.button = null
        }
      }

      // Create container with Shadow DOM for 100% CSS isolation
      this.container = document.createElement('div')
      this.container.id = 'synaplan-widget-host'
      this.container.setAttribute('data-testid', 'widget-host')

      // Set container styles (outside Shadow DOM)
      this.container.setAttribute(
        'style',
        `
        position: fixed !important;
        inset: 0 !important;
        z-index: 2147483647 !important;
        pointer-events: none !important;
      `
          .replace(/\s+/g, ' ')
          .trim()
      )

      document.body.appendChild(this.container)

      // Create Shadow DOM - provides 100% CSS isolation from parent page
      const shadow = this.container.attachShadow({ mode: 'open' })

      // Inject styles into Shadow DOM (not document.head!)
      const styleEl = document.createElement('style')
      styleEl.id = 'synaplan-widget-styles'
      styleEl.textContent = adaptStylesForShadowDom(widgetStyles.default)
      shadow.appendChild(styleEl)

      // Inject markdown-specific styles for tables, code blocks, etc.
      const markdownStyleEl = document.createElement('style')
      markdownStyleEl.id = 'synaplan-widget-markdown-styles'
      markdownStyleEl.textContent = markdownStyles.default
      shadow.appendChild(markdownStyleEl)

      // Create root element inside Shadow DOM for Vue to mount to
      const root = document.createElement('div')
      Object.assign(root, { id: 'synaplan-widget-root', lang: language })
      root.setAttribute(
        'style',
        `
        display: block;
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        font-size: 16px;
        line-height: 1.5;
        box-sizing: border-box;
        -webkit-font-smoothing: antialiased;
        -moz-osx-font-smoothing: grayscale;
      `
          .replace(/\s+/g, ' ')
          .trim()
      )
      shadow.appendChild(root)

      const resolvedTheme = this.config!.detectTheme
        ? this.detectHostTheme()
        : this.config!.defaultTheme

      this.app = createApp(ChatWidget.default, {
        widgetId: this.config!.widgetId,
        position: this.config!.position,
        primaryColor: this.config!.primaryColor,
        iconColor: this.config!.iconColor,
        defaultTheme: resolvedTheme,
        autoOpen: this.config!.autoOpen,
        openImmediately: this.shouldOpenImmediately,
        autoMessage: this.config!.autoMessage,
        messageLimit: this.config!.messageLimit,
        maxFileSize: this.config!.maxFileSize,
        widgetTitle: this.config!.widgetTitle,
        widgetSubtitle: this.config!.widgetSubtitle,
        aiAssistantName: this.config!.aiAssistantName,
        apiUrl: this.config!.apiUrl,
        allowFileUpload: this.config!.allowFileUpload,
        fileUploadLimit: this.config!.fileUploadLimit,
        hideButton: this.config!.lazy || this.config!.hideButton,
        fullscreenMode: this.config!.fullscreenMode,
        allowFullscreen: this.config!.allowFullscreen,
        ...this.visitorProps(),
        privacyPolicyUrl: this.config!.privacyPolicyUrl,
        disclosureCompany: this.config!.disclosureCompany,
        sessionMode: this.config!.sessionMode,
        humanHandoffEnabled: this.config!.humanHandoffEnabled,
        buttonIcon: this.config!.buttonIcon,
        buttonIconUrl: this.config!.buttonIconUrl,
        isPreview: false,
        realtime: this.config!.realtime,
        showPoweredBy: this.config!.showPoweredBy,
        poweredByLabel: this.config!.poweredByLabel,
        poweredByUrl: this.config!.poweredByUrl,
      })

      this.app.use(widgetI18n.i18n)
      this.app.mount(root)
      this.stopDropdownPlacement?.()
      const { installDropdownPlacement } = await import('./utils/dropdownPlacement')
      this.stopDropdownPlacement = installDropdownPlacement(shadow)

      if (this.config?.detectTheme) {
        this.startThemeObserver()
      }

      if (this.config?.lazy && this.button && !this.config?.hideButton) {
        const handleClose = () => {
          if (this.button) {
            this.button.style.display = 'flex'
            this.renderIcon(this.button)
            this.shouldOpenImmediately = false
          }
        }
        this.closeEventHandler = handleClose
        window.addEventListener('synaplan-widget-close', handleClose)
      }

      this.chatLoaded = true
    } catch (error) {
      console.error('Failed to load Synaplan Widget:', error)

      // Restore button on error
      if (this.button) {
        this.renderIcon(this.button)
      } else if (this.config?.lazy) {
        this.createButton()
      }

      this.chatLoading = false
    }
  }

  private async ensureVueLoaded(): Promise<void> {
    const vueUrl = this.config?.vueUrl

    // Vue is bundled into widget.js (via the inlined `import('vue')` below), so
    // by default we must NOT fetch it from an external CDN. Doing so was both
    // pointless (createApp comes from the bundle, not the global) and a hard
    // failure point: any host with a CSP that blocks cdn.jsdelivr.net — or a
    // flaky CDN — would reject here and take the whole widget down with a
    // "Failed to load Synaplan Widget" ("await in loadChat") error.
    //
    // Only load an external Vue when the caller EXPLICITLY opts in by passing a
    // non-empty `vueUrl` string. undefined (default) and null both skip loading.
    if (typeof vueUrl !== 'string' || vueUrl.length === 0) {
      return
    }

    // Explicit external Vue requested — respect an already-present global.
    if ((window as Window & { Vue?: unknown }).Vue) {
      return
    }

    return new Promise((resolve, reject) => {
      const script = document.createElement('script')
      script.src = vueUrl
      script.onload = () => resolve()
      script.onerror = () => reject(new Error(`Failed to load Vue.js from ${vueUrl}`))
      document.head.appendChild(script)
    })
  }

  destroy() {
    if (this.themeObserver) {
      this.themeObserver.disconnect()
      this.themeObserver = null
    }

    if (this.closeEventHandler) {
      window.removeEventListener('synaplan-widget-close', this.closeEventHandler)
      this.closeEventHandler = null
    }

    this.stopDropdownPlacement?.()
    this.stopDropdownPlacement = null

    if (this.app) {
      this.app.unmount()
      this.app = null
    }

    if (this.container && this.container.parentNode) {
      this.container.parentNode.removeChild(this.container)
      this.container = null
    }

    if (this.button && this.button.parentNode) {
      this.button.parentNode.removeChild(this.button)
      this.button = null
    }

    this.config = null
    this.chatLoaded = false
  }

  async open() {
    if (!this.config) return

    if (!this.chatLoaded && !this.chatLoading) {
      this.shouldOpenImmediately = true
      await this.loadChat()
      return
    }

    window.dispatchEvent(
      new CustomEvent('synaplan-widget-open', {
        detail: { widgetId: this.config.widgetId },
      })
    )
  }

  close() {
    if (!this.config) return
    window.dispatchEvent(
      new CustomEvent('synaplan-widget-close', {
        detail: { widgetId: this.config.widgetId },
      })
    )
  }

  startNewChat() {
    if (!this.config) return
    window.dispatchEvent(
      new CustomEvent('synaplan-widget-new-chat', {
        detail: { widgetId: this.config.widgetId },
      })
    )
  }
}

const widgetInstance = new SynaplanWidget()

export default {
  init(config: WidgetConfig) {
    if (!config.apiUrl) {
      config.apiUrl = detectApiUrl()
    }
    return widgetInstance.init(config)
  },
  destroy: () => widgetInstance.destroy(),
  open: () => widgetInstance.open(),
  close: () => widgetInstance.close(),
  startNewChat: () => widgetInstance.startNewChat(),
}
