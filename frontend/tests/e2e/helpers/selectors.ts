/** Global notification toasts (useNotification / showError) */
const notificationError = '[data-testid="comp-notification-item"][data-notification-type="error"]'

export const selectors = {
  notification: {
    /** Error toast – use for fail-fast when racing with success state */
    error: notificationError,
    success: '[data-testid="comp-notification-item"][data-notification-type="success"]',
    action: '[data-testid="btn-notification-action"]',
  },
  login: {
    email: '#email',
    password: '#password',
    submit: 'button[type="submit"]',
    signUpLink: '[data-testid="link-signup"]',
    errorAlert: '[data-testid="alert-login-error"]',
    unverifiedAlert: '[data-testid="alert-login-unverified"]',
    resendVerificationLink: '[data-testid="link-login-resend-verification"]',
  },
  register: {
    fullName: '[data-testid="input-full-name"]',
    email: '[data-testid="input-email"]',
    password: '[data-testid="input-password"]',
    confirmPassword: '[data-testid="input-confirm-password"]',
    submit: '[data-testid="btn-register"]',
    successSection: '[data-testid="section-registration-success"]',
    /** Shown when backend/register returns error (use with race(success, error) for fail-fast) */
    errorAlert: '[data-testid="alert-register-error"]',
    backToLoginBtn: '[data-testid="btn-goto-login"]',
  },
  verifyEmail: {
    successState: '[data-testid="state-success"]',
    goToLoginLink: '[data-testid="link-success-login"]',
    resendBtn: '[data-testid="btn-resend-email"]',
    resendSuccess: '[data-testid="alert-resend-success"]',
  },
  /**
   * The in-app header used to host mode/theme/language toggles, but those
   * moved to the Settings page and the header is now mobile-only with just
   * a sidebar burger. The toggles below still render on the unauthenticated
   * Register/VerifyEmail pages.
   */
  authPageToggles: {
    themeToggle: '[data-testid="btn-theme-toggle"]',
    languageToggle: '[data-testid="btn-language-toggle"]',
  },
  settings: {
    page: '[data-testid="page-settings"]',
    languageSection: '[data-testid="section-language-settings"]',
    languageGrid: '[data-testid="grid-language-options"]',
    btnLanguage: (lang: string) => `[data-testid="btn-language-${lang}"]`,
    themeSection: '[data-testid="section-theme-settings"]',
    btnThemeLight: '[data-testid="btn-theme-light"]',
    btnThemeDark: '[data-testid="btn-theme-dark"]',
    btnThemeSystem: '[data-testid="btn-theme-system"]',
  },
  nav: {
    sidebar: '[data-testid="comp-sidebar-v2"]',
    sidebarPanel: '[data-testid="section-sidebar-panel"]',
    /** The running version, at the foot of the rail */
    sidebarVersion: '[data-testid="section-sidebar-v2-version"]',
    /** Rail hover tooltip. Clicking the icon hides it after a short leave fade. */
    sidebarRailTooltip: '[data-testid="tooltip-sidebar-rail"]',
    /** Desktop chats column (recent chats, new chat, all chats). */
    sidebarChats: '[data-testid="section-sidebar-chats"]',
    navDropdown: '[data-testid="dropdown-sidebar-v2-nav"]',
    /** Second-level Manage flyout — retired on desktop; panel groups replaced it. */
    navSubDropdown: '[data-testid="dropdown-sidebar-v2-nav-sub"]',
    flyoutGroup: (key: string) => `[data-testid="btn-sidebar-v2-group-${key}"]`,
    panelGroup: (key: string) => `[data-testid="section-sidebar-group-${key}"]`,
    mobileMoreGroup: (key: string) => `[data-testid="btn-mobile-more-group-${key}"]`,
    /** Full-screen backdrop behind an open rail flyout; click it to dismiss. */
    navOverlay: '[data-testid="overlay-sidebar-v2-nav"]',
    /** Expand sidebar when collapsed (so chat dropdown is visible) */
    sidebarExpand: '[data-testid="btn-sidebar-expand"]',
    sidebarV2Expand: '[data-testid="btn-sidebar-v2-expand"]',
    /** V2 sidebar: single plus button to start new chat (no toggle/dropdown) */
    sidebarV2NewChat: '[data-testid="btn-sidebar-v2-new-chat"]',
    /** §4.3: mobile push-drawer (replaces the bottom tab bar) */
    mobileDrawer: '[data-testid="nav-mobile-drawer"]',
    /** Fixed top-left toggle that opens/closes the push-drawer */
    mobileDrawerToggle: '[data-testid="btn-mobile-drawer-toggle"]',
    /** Tap-catcher over the peeking content that closes the drawer */
    mobileDrawerScrim: '[data-testid="btn-mobile-drawer-scrim"]',
    mobileNew: '[data-testid="btn-mobile-nav-new"]',
    mobileHistory: '[data-testid="btn-mobile-nav-history"]',
    mobileFiles: '[data-testid="btn-mobile-nav-files"]',
    mobileMore: '[data-testid="btn-mobile-nav-more"]',
    /** Inline "More" section that expands under the primary buttons */
    mobileMoreSheet: '[data-testid="sheet-mobile-more"]',
    mobileMoreAccountSection: '[data-testid="section-mobile-more-account"]',
    mobileMoreChannels: '[data-testid="btn-mobile-more-manage"]',
    mobileMoreManage: '[data-testid="btn-mobile-more-manage"]',
    mobileMoreApps: '[data-testid="link-mobile-more-apps"]',
    mobileMorePreferences: '[data-testid="btn-mobile-more-preferences"]',
    /** In-drawer chat history (paginated, infinite scroll) */
    mobileHistorySection: '[data-testid="section-mobile-history"]',
    mobileHistoryList: '[data-testid="list-mobile-history"]',
    mobileHistoryRow: '[data-testid="row-mobile-history"]',
    mobileHistorySentinel: '[data-testid="sentinel-mobile-history"]',
    /**
     * V2 sidebar nav testids use STABLE KEYS (`btn-sidebar-v2-nav-<key>`,
     * `link-sidebar-v2-<key>`) — decoupled from route paths so URL migrations
     * never rename selectors (navigation IA cleanup, phase 0.5).
     */
    /** V2 sidebar: Chats rail icon. The list lives in the context panel. */
    sidebarV2ChatNav: '[data-testid="btn-sidebar-v2-nav-chat"]',
    /** Chats panel footer — opens All chats (`/chats`) */
    chatV2ShowAll: '[data-testid="btn-chat-v2-show-all"]',
    /** V2 sidebar: Library rail icon */
    sidebarV2Files: '[data-testid="btn-sidebar-v2-nav-files"]',
    /** V2 sidebar: Assistants rail icon */
    sidebarV2Assistants: '[data-testid="btn-sidebar-v2-nav-assistants"]',
    /** V2 sidebar: Channels rail icon */
    sidebarV2Channels: '[data-testid="btn-sidebar-v2-nav-channels"]',
    /** @deprecated The Manage rail item was split into Assistants and Channels. */
    sidebarV2Manage: '[data-testid="btn-sidebar-v2-nav-assistants"]',
    /** Alias kept while specs migrate off the old AI Setup rail item */
    sidebarV2AiSetup: '[data-testid="btn-sidebar-v2-nav-assistants"]',
    /** V2 sidebar: admin / Operate nav icon (admin only) */
    sidebarV2Admin: '[data-testid="btn-sidebar-v2-nav-admin"]',
    /** V2 rail: always-visible label node inside each nav button (§4.1 #3) */
    railLabel: '.v2-rail-label',
    /** V2 flyout: child links (stable keys) */
    flyoutLinkInbound: '[data-testid="link-sidebar-v2-inbound"]',
    flyoutLinkChatWidget: '[data-testid="link-sidebar-v2-chat-widget"]',
    flyoutLinkMailHandler: '[data-testid="link-sidebar-v2-mail-handler"]',
    flyoutLinkApiDocs: '[data-testid="link-sidebar-v2-api-docs"]',
    /** Channels flyout children shown only when Saved Tasks is enabled (features.savedTasks) */
    flyoutLinkConnections: '[data-testid="link-sidebar-v2-connections"]',
    flyoutLinkSavedTasks: '[data-testid="link-sidebar-v2-saved-tasks"]',
    /** Apps panel: directory and connected apps */
    flyoutLinkApps: '[data-testid="link-sidebar-v2-apps"]',
    flyoutLinkAppsConnected: '[data-testid="link-sidebar-v2-apps-connected"]',
    flyoutLinkAiModels: '[data-testid="link-sidebar-v2-ai-models"]',
    flyoutLinkAiAccounts: '[data-testid="link-sidebar-v2-ai-accounts"]',
    flyoutLinkTaskPrompts: '[data-testid="link-sidebar-v2-task-prompts"]',
    flyoutLinkSavedPrompts: '[data-testid="link-sidebar-v2-saved-prompts"]',
    flyoutLinkAdminDashboard: '[data-testid="link-sidebar-v2-admin-dashboard"]',
    flyoutLinkAdminPeople: '[data-testid="link-sidebar-v2-admin-people"]',
    flyoutLinkAdminSetup: '[data-testid="link-sidebar-v2-admin-setup"]',
    flyoutLinkAdminConfig: '[data-testid="link-sidebar-v2-admin-config"]',
    /** V2 chat list: container visible when at least one chat exists; use to wait before targeting rows */
    chatManagerListRows: '[data-testid="list-chat-manager-rows"]',
    /** V2 chat list: one row per chat; scope menu to this */
    chatV2Row: '[data-testid="row-chat-v2"]',
    /** V2 chat row: 3-dots menu button */
    chatV2RowMenu: '[data-testid="btn-chat-v2-row-menu"]',
    /** V2 chat context menu: Share button */
    chatV2Share: '[data-testid="btn-chat-v2-share"]',
    /** V2 chat context menu: Rename button (opens dialog prompt) */
    chatV2Rename: '[data-testid="btn-chat-v2-rename"]',
    /** V2 chat context menu: Delete button (opens danger confirm) */
    chatV2Delete: '[data-testid="btn-chat-v2-delete"]',
  },
  models: {
    page: '[data-testid="page-config-ai-models"]',
    /** The removed planner card (§0 #20); the page must not show it */
    plannerSection: '[data-testid="section-routing-planner-model"]',
    capabilityItem: '[data-testid="item-capability"]',
    capabilityDropdown: '[data-testid="btn-model-dropdown"]',
    capabilityOption: '[data-testid="btn-model-option"]',
    resetDefaults: '[data-testid="btn-reset-defaults"]',
  },
  rag: {
    page: '[data-testid="page-rag-search"]',
    queryInput: '[data-testid="input-query"]',
    searchButton: '[data-testid="btn-search"]',
    /** Folder filter: searches only the files of the knowledge folder with this name */
    groupKeyInput: '[data-testid="input-group-key"]',
    searchSummary: '[data-testid="text-search-summary"]',
    resultsSection: '[data-testid="section-results"]',
    resultItem: '[data-testid="item-result"]',
  },
  chat: {
    newChatButton: '[data-testid="btn-chat-new-dropdown"]',
    chatBtnToggle: '[data-testid="btn-chat-toggle"]',
    /** Sticky composer bar; its bottom edge must meet the keyboard */
    composer: '[data-testid="comp-chat-input"]',
    messageArea: '[data-testid="section-messages"]',
    textInput: '[data-testid="input-chat-message"]',
    sendBtn: '[data-testid="btn-chat-send"]',
    /** Slash-command menu, open while the composer text starts with "/" */
    commandPalette: '[data-testid="comp-command-palette"]',
    fileMentionPalette: '[data-testid="comp-file-mention-palette"]',
    composerCard: '[data-testid="comp-chat-input-shell"]',
    /** "+" menu trigger in the composer (holds attach, tools and knowledge) */
    plusToggle: '[data-testid="btn-chat-plus"]',
    /** "+" menu panel (opens upward) */
    plusPanel: '[data-testid="dropdown-plus-panel"]',
    /** Attach-files row inside the "+" menu */
    attachBtn: '[data-testid="btn-plus-attach"]',
    fileInput: '[data-testid="input-chat-file"]',
    messageContainer: '[data-testid="message-container"]',
    aiAnswerBubble: '[data-testid="assistant-message-bubble"]',
    /** Empty-state for a new/empty chat (shown while messages.length === 0 && !isLoadingMessages). Use to assert that a fresh chat is fully committed before counting bubbles. */
    stateEmpty: '[data-testid="state-empty"]',
    /** Gone from the empty chat; the landing test asserts it stays absent. */
    companionLinks: '[data-testid="comp-companion-links"]',
    selfAwareEmptyHint: '[data-testid="self-aware-empty-hint"]',
    selfAwareEmptyHintBtn: '[data-testid="btn-self-aware-empty-hint"]',
    userMessageBubble: '[data-testid="user-message-bubble"]',
    /** Terminal: present when streaming finished */
    chatDone: '[data-testid="message-done"]',
    /** Terminal: present when the assistant turn ended in an error notice */
    chatError: '[data-testid="chat-error-notice"]',
    /** The human-readable sentence inside {@link chatError} */
    chatErrorBody: '[data-testid="chat-error-body"]',
    messageUser: '[data-testid="message-user"]',
    messageAssistant: '[data-testid="message-assistant"]',
    /** Present inside assistant bubble when streaming finished (prefer over loader hidden) */
    messageDone: '[data-testid="message-done"]',
    loadIndicator: '[data-testid="loading-typing-indicator"]',
    /** Fallback typing-dots shown before the first SSE status event arrives (issue #902) */
    loadIndicatorInitial: '[data-testid="loading-initial-indicator"]',
    /** Wrapper that contains only the generated answer body (no timestamp, no footer). Use this for asserting reply text. */
    assistantAnswerBody: '[data-testid="section-message-text"]',
    messageText: '[data-testid="message-text"]',
    /** A numbered citation in a reply; a click opens the reply's source list at that source */
    citation: '[data-source-index]',
    /** The reply's sources, open after the Sources toggle or a citation click */
    sourcesList: '[data-testid="message-sources-list"]',
    /** Documents from the user's library that the reply drew on, listed by file name under the answer */
    knowledgeSources: '[data-testid="knowledge-sources"]',
    /** Classes the KaTeX library puts on its own output inside a message */
    katexFormula: '.katex',
    katexDisplay: '.katex-display',
    katexError: '.katex-error',
    /** Footer of a message: when it was written, its details, the pager of its versions, "…" */
    messageTime: '[data-testid="message-time"]',
    messageInfo: '[data-testid="btn-message-info"]',
    messageVersions: '[data-testid="message-versions"]',
    messageMore: '[data-testid="btn-message-more"]',
    /** Audio player section rendered for an `audio` message part (TTS / voice reply / uploads) */
    messageAudio: '[data-testid="section-message-audio"]',
    // The "Again with… ▾" control is a single button that opens the model
    // dropdown; picking a model re-runs the prompt. (Previously a split button +
    // separate toggle — now unified, so both aliases point to the same element.)
    againBtn: '[data-testid="btn-message-again"]',
    againDropdown: '[data-testid="btn-message-again"]',
    againDropdownPanel: '[data-testid="dropdown-again-models"]',
    againDropdownItem: 'button.dropdown-item',
    modelToggle: '[data-testid="btn-model-toggle"]',
    modelPanel: '[data-testid="dropdown-model-panel"]',
    toolsToggle: '[data-testid="btn-tools-toggle"]',
    toolsPanel: '[data-testid="dropdown-tools-panel"]',
    toolsActiveBadge: '[data-testid="badge-tools-active"]',
    toolThinking: '[data-testid="btn-tool-thinking"]',
    toolVoiceReply: '[data-testid="btn-tool-voice-reply"]',
    toolEnhance: '[data-testid="btn-tool-enhance"]',
    enhanceButton: '[data-testid="btn-chat-enhance"]',
    toolSummarize: '[data-testid="btn-tool-summarize"]',
    summarizeOptions: '[data-testid="summarize-options"]',
    /** Sources (N) dropdown toggle — appears on messages that used web search */
    sourcesToggle: '[data-testid="btn-message-sources-toggle"]',
    /** The steps of an answer that was made in steps, above its bubble */
    runSteps: '[data-testid="run-steps"]',
    /** A tool the run has called, with its result; there once the result is in */
    runTool: '[data-testid="btn-run-tool"]',
    /** A web page an answer links in its text */
    messageWebLink: '[data-testid="message-text"] a[href^="http"]',
    /** Download button on a file an answer or a question carries */
    messageFileDownload: '[data-testid="btn-message-file-download"]',
    knowledgeFolderBtn: '[data-testid="btn-knowledge-folder"]',
    knowledgeFolderPanel: '[data-testid="dropdown-knowledge-folder"]',
    knowledgeFolderNone: '[data-testid="opt-knowledge-folder-none"]',
    manageFoldersLink: '[data-testid="link-manage-knowledge-folders"]',
    toolWebSearch: '[data-testid="btn-tool-web-search"]',
    toolImageGen: '[data-testid="btn-tool-image-gen"]',
    toolVideoGen: '[data-testid="btn-tool-video-gen"]',
    /** Retired composer controls — asserted ABSENT as a regression guard */
    legacyThinkingPill: '[data-testid="btn-chat-thinking"]',
    legacyVoiceReplyPill: '[data-testid="btn-chat-voice-reply"]',
    legacyManageKnowledgeGroupsBtn: '[data-testid="btn-manage-knowledge-groups"]',
  },
  incognito: {
    /** Session toggle button — rendered twice (mobile + desktop), scope via desktopSection */
    toggle: '[data-testid="btn-incognito-toggle"]',
    /** Desktop wrapper of the toggle (floats over the message area) */
    desktopSection: '[data-testid="section-incognito-toggle-desktop"]',
    /** Banner above the composer while an incognito session is active */
    banner: '[data-testid="banner-incognito"]',
  },
  research: {
    /** The research inside the reply bubble; `data-status` carries the run status */
    turn: '[data-testid="research-turn"]',
    /** The one line under a finished run; a click opens its phases */
    stepsToggle: '[data-testid="btn-research-steps"]',
    /** One phase of the run; `data-phase` names it, `data-state` is done, active or upcoming */
    phase: (id: 'understand' | 'plan' | 'gather' | 'write' | 'check') =>
      `[data-testid="research-phase"][data-phase="${id}"]`,
    phaseToggle: '[data-testid="btn-research-phase"]',
    phaseSummary: '[data-testid="text-research-phase-summary"]',
    steps: '[data-testid="list-research-steps"]',
    lookDeeper: '[data-testid="btn-look-deeper"]',
    download: '[data-testid="btn-research-download"]',
    downloadFormat: (format: 'docx' | 'html' | 'md') =>
      `[data-testid="btn-research-download-${format}"]`,
    /** Admin tab: research on or off for the installation; `aria-checked` is the state */
    adminEnabled: '[data-testid="research-admin-enabled"]',
  },
  approval: {
    /** The card an answer shows before it saves or sends something outside the chat. */
    approve: '[data-testid="approval-approve"]',
  },
  multitask: {
    /** Task-plan block inside the assistant bubble (multi-node DAG turns) */
    plan: '[data-testid="task-plan"]',
    /** Per-node task card; n = node index (task-card-n1, task-card-n2, …) */
    card: (n: number) => `[data-testid="task-card-n${n}"]`,
    /** Assembled answer text outside the task-plan block (compose_reply output) */
    answerTextOutsidePlan:
      '[data-testid="message-text"]:not([data-testid="task-plan"] [data-testid="message-text"])',
  },
  share: {
    shareButton: '[data-testid="btn-chat-share"]',
    shareModal: '[data-testid="modal-chat-share"]',
    iamShareModal: '[data-testid="modal-iam-share"]',
    iamShareClose: '[data-testid="btn-iam-share-close"]',
    iamPublicLink: '[data-testid="btn-iam-public-link"]',
    iamPermission: '[data-testid="btn-iam-permission"]',
    iamPermissionLevel: (level: string) => `[data-testid="btn-iam-permission-${level}"]`,
    iamSubjectSearch: '[data-testid="input-iam-subject-search"]',
    iamSubjectGroup: '[data-testid^="btn-iam-subject-group-"]',
    iamSubjectUser: '[data-testid^="btn-iam-subject-user-"]',
    iamShareConfirm: '[data-testid="btn-iam-share-confirm"]',
    iamConsequence: '[data-testid="iam-share-consequence"]',
    iamShareRow: '[data-testid^="iam-share-row-"]',
    iamShareRemove: '[data-testid^="btn-iam-share-remove-"]',
    modalRoot: '[data-testid="modal-chat-share-root"]',
    shareCreate: '[data-testid="btn-chat-share-make-public"]',
    shareLinkInput: '[data-testid="share-link-input"]',
    shareDone: '[data-testid="share-done"]',
    makePublicBtn: '[data-testid="btn-chat-share-make-public"]',
    copyBtn: '[data-testid="btn-chat-share-copy"]',
    closeBtn: '[data-testid="btn-chat-share-close"]',
    revokeBtn: '[data-testid="btn-chat-share-revoke"]',
    /** Sidebar: menu toggle per chat entry (open first, then click share) */
    sidebarEntryMenu: '[data-testid="btn-chat-entry-menu"]',
    /** Sidebar: share action inside dropdown */
    sidebarShareBtn: '[data-testid="btn-chat-entry-share"]',
    /** Chat dropdown (nav left): section visible when chat toggle is open */
    chatDropdownSection: '[data-testid="section-chat-dropdown"]',
    /** Chat dropdown: one row per chat; scope menu/share to this row */
    chatDropdownRow: '[data-testid="row-chat-item"]',
    /** Scoped to chatDropdownRow: menu (three dots), share, rename, delete buttons */
    chatMenuButton: '[data-testid="btn-chat-menu"]',
    chatShareButton: '[data-testid="btn-chat-share"]',
    chatRenameButton: '[data-testid="btn-chat-rename"]',
    chatDeleteButton: '[data-testid="btn-chat-delete"]',
    /** Chat dropdown: item button (title) – scope by chatDropdownRow */
    chatDropdownFirstItem: '[data-testid="btn-chat-item"]',
    /** Chat browser: share button on chat card (no dropdown) */
    browserShareBtn: '[data-testid="btn-chat-share"]',
    /** Share link URL (read-only text in modal) */
    shareLink: '[data-testid="share-link-input"]',
  },
  /** A project chat several people write in. */
  writingTogether: {
    author: '[data-testid="message-author"]',
    replyTo: '[data-testid="message-reply-to"]',
    line: '[data-testid="together-line"]',
    askAiHint: '[data-testid="together-ask-ai"]',
    replyToAnswer: '[data-testid="btn-reply-to-answer"]',
    mentionTarget: '[data-testid="item-mention-target"]',
    editMessage: '[data-testid="btn-message-edit"]',
  },
  sharedChat: {
    sharedChatRoot: '[data-testid="shared-chat-root"]',
    sharedMessageList: '[data-testid="shared-message-list"]',
    /** Shared page root (read-only view) */
    page: '[data-testid="page-shared-chat"]',
    loading: '[data-testid="state-loading"]',
    error: '[data-testid="state-error"]',
    content: '[data-testid="section-chat-content"]',
    messagesSection: '[data-testid="shared-message-list"]',
    messageItem: '[data-testid="item-message"]',
    /** Optional: add data-testid="badge-read-only" in app for explicit read-only indicator */
    badgeReadOnly: '[data-testid="badge-read-only"]',
  },
  files: {
    page: '[data-testid="page-files-upload"]',
    uploadForm: '[data-testid="section-upload-form"]',
    fileInput: '[data-testid="input-files"]',
    uploadButton: '[data-testid="btn-upload"]',
    /** Shown while an upload runs; removed (after a fade) once it has finished */
    uploadProgress: '[data-testid="upload-progress"]',
    table: '[data-testid="section-table"]',
    fileRow: '[data-testid="item-file"]',
    emptyState: '[data-testid="state-empty"]',
    /** Toolbar: opens the inline "New folder" input row */
    btnNewFolder: '[data-testid="btn-new-folder"]',
    inputNewFolderToolbar: '[data-testid="input-new-folder-toolbar"]',
    btnNewFolderCreate: '[data-testid="btn-new-folder-create"]',
    /** Root view: one card per knowledge folder */
    folderCard: (name: string) => `[data-testid="folder-card-${name}"]`,
    /** Folder card hover action: open a chat scoped to this folder */
    btnUseInChat: (name: string) => `[data-testid="btn-use-in-chat-${name}"]`,
    /** Folder card, always visible top-left (IAM sharing on): open the share dialog */
    btnShareFolder: (name: string) => `[data-testid="btn-share-folder-${name}"]`,
    /** Folder view: back to the root file list */
    btnBackToRoot: '[data-testid="btn-back-to-root"]',
    /** Folder view: shown when the open folder has no files left */
    stateEmptyFolder: '[data-testid="state-empty-folder"]',
    /** File row action: delete this file (opens ConfirmDialog) */
    btnDeleteFile: '[data-testid="btn-delete"]',
    /** Library section links in the desktop sidebar */
    linkBrowse: '[data-testid="link-sidebar-v2-files-browse"]',
    linkSearch: '[data-testid="link-sidebar-v2-files-search"]',
    linkIncoming: '[data-testid="link-sidebar-v2-files-incoming"]',
    linkGenerated: '[data-testid="link-sidebar-v2-files-generated"]',
    linkWorkspace: '[data-testid="link-sidebar-v2-files-workspace"]',
    linkVectors: '[data-testid="link-sidebar-v2-files-vectors"]',
    /** Sub-view page roots reached from the library sidebar */
    pageIncoming: '[data-testid="page-files-incoming"]',
    pageGenerated: '[data-testid="page-files-generated"]',
    pageWorkspace: '[data-testid="page-files-workspace"]',
    pageVectors: '[data-testid="page-vector-storage"]',
    /** Workspace page (COMPUTE.WORKSPACES_ENABLED on): list, preview dialog, delete, states */
    workspaceFiles: '[data-testid="workspace-files"]',
    workspaceEmpty: '[data-testid="workspace-empty"]',
    workspaceError: '[data-testid="workspace-error"]',
    workspacePreview: '[data-testid="workspace-preview"]',
    btnWorkspacePreview: '[data-testid="btn-workspace-preview"]',
    btnWorkspacePreviewClose: '[data-testid="btn-workspace-preview-close"]',
    btnWorkspaceDelete: '[data-testid="btn-workspace-delete"]',
    btnWorkspaceRetry: '[data-testid="btn-workspace-retry"]',
    btnWorkspaceEmptyChat: '[data-testid="btn-workspace-empty-chat"]',
  },
  fileSelection: {
    modal: '[data-testid="modal-file-selection"]',
    uploadButton: '[data-testid="btn-file-selection-upload"]',
    attachButton: '[data-testid="btn-file-selection-attach"]',
  },
  userMenu: {
    button: '[data-testid="btn-sidebar-v2-user"]',
    dropdown: '[data-testid="dropdown-sidebar-v2-user"]',
    /** Full-screen catcher behind the account menu. Clicking it closes the menu. */
    overlay: '[data-testid="overlay-sidebar-v2-user"]',
    /** Avatar menu entry for the /settings page — labeled "Profile" */
    preferencesBtn: '[data-testid="btn-sidebar-v2-profile"]',
    profileBtn: '[data-testid="btn-sidebar-v2-profile"]',
    statisticsBtn: '[data-testid="btn-sidebar-v2-statistics"]',
    /** PRO accounts: Subscription lives in the profile sidebar, not the account menu. */
    subscriptionLink: '[data-testid="link-sidebar-v2-subscription"]',
    upgradeBtn: '[data-testid="btn-sidebar-v2-upgrade"]',
    logoutBtn: '[data-testid="btn-sidebar-v2-logout"]',
    memoriesBtn: '[data-testid="btn-sidebar-v2-memories"]',
    incomingToggle: '[data-testid="btn-sidebar-v2-incoming-toggle"]',
  },
  oidc: {
    keycloakButton: '[data-testid="btn-social-keycloak"]',
    keycloakUsername: '#username',
    keycloakPassword: '#password',
    keycloakSubmit: '#kc-login',
    redirectSection: '[data-testid="section-oidc-redirect"]',
    sessionExpiredSection: '[data-testid="section-oidc-session-expired"]',
  },
  loggedOut: {
    page: '[data-testid="page-logged-out"]',
    loginAgainBtn: '[data-testid="btn-login-again"]',
  },
  accountDeletion: {
    /** Public page (Google Play requirement) — reachable without login */
    page: '[data-testid="page-account-deletion"]',
    /** CTA linking to the in-app profile where the account is actually deleted */
    profileLink: '[data-testid="link-profile-delete"]',
  },
  widgets: {
    page: '[data-testid="page-widgets"]',
    createButton: '[data-testid="btn-create-widget"]',
    wizard: {
      modal: '[data-testid="modal-widget-wizard"]',
      nameInput: '[data-testid="input-widget-name"]',
      websiteInput: '[data-testid="input-website-url"]',
      nextButton: '[data-testid="btn-wizard-next"]',
      backButton: '[data-testid="btn-wizard-back"]',
      createButton: '[data-testid="btn-create"]',
      cancelButton: '[data-testid="btn-cancel"]',
    },
    successModal: {
      modal: '[data-testid="modal-widget-success"]',
      embedCode: '[data-testid="section-embed-code"]',
      testButton: '[data-testid="btn-test-widget"]',
      closeButton: '[data-testid="btn-close"]',
    },
    widgetCard: {
      item: '[data-testid="item-widget"]',
      embedButton: '[data-testid="btn-widget-embed"]',
      testButton: '[data-testid="btn-widget-test"]',
      advancedButton: '[data-testid="btn-widget-advanced"]',
    },
    detailPage: {
      settingsButton: '[data-testid="btn-widget-settings"]',
    },
    testChatOverlay: '[data-testid="test-chat-overlay"]',
    advancedConfig: {
      modal: '[data-testid="modal-advanced-config"]',
      tabButton: '[data-testid="btn-tab"]',
      // Tabs are grouped into condensed dropdowns; open the matching group
      // before clicking a tab item.
      tabGroupSetup: '[data-testid="btn-tab-group-setup"]',
      tabGroupSecurityLegal: '[data-testid="btn-tab-group-security-legal"]',
      tabGroupAiSetup: '[data-testid="btn-tab-group-ai-setup"]',
      tabButtonBranding: '[data-testid="btn-tab-branding"]',
      tabButtonBehavior: '[data-testid="btn-tab-behavior"]',
      tabButtonSecurity: '[data-testid="btn-tab-security"]',
      tabButtonAssistant: '[data-testid="btn-tab-assistant"]',
      behaviorTab: '[data-testid="section-behavior"]',
      securityTab: '[data-testid="section-security"]',
      assistantTab: '[data-testid="section-assistant"]',
      allowFileUploadLabel: '[data-testid="label-allow-file-upload"]',
      allowFileUploadCheckbox: '[data-testid="input-allow-file-upload"]',
      /** Visible only while allowFileUpload is checked (v-if) */
      fileUploadLimitInput: '[data-testid="input-file-limit"]',
      /** AI-Setup tab: switch from AI-generated to manual prompt editing */
      manualCreateButton: '[data-testid="btn-manual-create"]',
      autoMessageInput: '[data-testid="input-auto-message"]',
      messageLimitInput: '[data-testid="input-message-limit"]',
      maxFileSizeInput: '[data-testid="input-max-file-size"]',
      promptContentInput: '[data-testid="input-prompt-content"]',
      selectionRulesInput: '[data-testid="input-selection-rules"]',
      domainInput: '[data-testid="input-domain"]',
      addDomainButton: '[data-testid="btn-add-domain"]',
      saveButton: '[data-testid="btn-save"]',
      closeButton: '[data-testid="btn-close"]',
    },
    /** Operator view of one widget's chats: /channels/widgets/:widgetId/chats */
    sessions: {
      page: '[data-testid="page-widget-sessions"]',
      item: '[data-testid="item-widget-session"]',
      /** Header counters (desktop row); the number is in data-count */
      statTotal: '[data-testid="widget-sessions-stat-total"]',
      statAi: '[data-testid="widget-sessions-stat-ai"]',
      statHuman: '[data-testid="widget-sessions-stat-human"]',
      takeOverButton: '[data-testid="btn-widget-session-takeover"]',
      handBackButton: '[data-testid="btn-widget-session-handback"]',
      userMessage: '[data-testid="widget-session-message"][data-sender="user"]',
      systemMessage: '[data-testid="widget-session-message"][data-sender="system"]',
    },
  },
  widget: {
    // Shadow DOM Host: The widget creates a shadow root inside this element
    // Use .locator() to access elements inside Shadow DOM
    host: '[data-testid="widget-host"]',
    // Button is attached directly to body (not in Shadow DOM) for easier styling/positioning
    button: '#synaplan-widget-button',
    /** Rendered by the widget-test.html fixture page when the script fails to load */
    loadError: '[data-testid="widget-load-error"]',
    // Elements inside Shadow DOM - must be accessed via host.locator()
    chatWindow: '[data-testid="section-chat-window"]',
    messagesContainer: '[data-testid="section-messages"]',
    input: '[data-testid="input-message"]',
    sendButton: '[data-testid="btn-send"]',
    attachButton: '[data-testid="btn-attach"]',
    fileInput: '[data-testid="input-file"]',
    // Outer message containers (user + assistant) – use these for counting
    messageContainers: '[data-testid="message-user"], [data-testid="message-assistant"]',
    messageContainerByRole: (role: string) => `[data-testid="message-${role}"]`,
    // Message text selectors
    messageAiText: '[data-testid="message-ai-text"]',
    messageAutoText: '[data-testid="message-auto-text"]',
    messageUserText: '[data-testid="message-user-text"]',
    /** E2E: present in assistant bubble when streaming finished */
    messageDone: '[data-testid="message-done"]',
    closeButton: '[data-testid="btn-close"]',
    themeButton: '[data-testid="btn-theme"]',
    fullscreenButton: '[data-testid="btn-fullscreen"]',
    fullscreenBackdrop: '[data-testid="fullscreen-backdrop"]',
    root: '[data-testid="comp-chat-widget"]',
    // Error and warning selectors
    warningMessageLimit: '[data-testid="warning-message-limit"]',
    errorMessageLimitReached: '[data-testid="error-message-limit-reached"]',
    errorFileUpload: '[data-testid="error-file-upload"]',
    errorFileUploadLimit: '[data-testid="error-file-upload-limit"]',
    errorFileSize: '[data-testid="error-file-size"]',
    removeFileButton: (index: number) => `[data-testid="btn-remove-file-${index}"]`,
  },
  subscription: {
    page: '[data-testid="page-subscription"]',
    sectionCurrentPlan: '[data-testid="section-current-plan"]',
    badgeCurrentLevel: '[data-testid="badge-current-level"]',
    badgeStatus: '[data-testid="badge-subscription-status"]',
    btnOpenPortal: '[data-testid="btn-open-portal"]',
    cardPlan: '[data-testid="card-plan"]',
    btnSelectEdu: '[data-testid="btn-select-edu"]',
    btnSelectCore: '[data-testid="btn-select-core"]',
    btnSelectPro: '[data-testid="btn-select-pro"]',
    btnSelectTeam: '[data-testid="btn-select-team"]',
    btnSelectBusiness: '[data-testid="btn-select-business"]',
    /** Visible inside section-current-plan when subscription is scheduled to cancel at period end */
    textCancelDate: '[data-testid="text-cancel-date"]',
    /** Visible inside section-current-plan during normal active periods (mutually exclusive with textCancelDate) */
    textNextBilling: '[data-testid="text-next-billing"]',
    /** Visible above section-current-plan when paymentFailed=true OR status='past_due' (issue #856) */
    sectionPaymentFailed: '[data-testid="section-payment-failed"]',
    /** Inside sectionPaymentFailed — opens the Stripe customer portal so the user can update their card */
    btnFixPayment: '[data-testid="btn-fix-payment"]',
  },
  subscriptionSuccess: {
    page: '[data-testid="page-subscription-success"]',
    stateSyncing: '[data-testid="state-syncing"]',
    stateSyncSuccess: '[data-testid="state-sync-success"]',
    stateSyncError: '[data-testid="state-sync-error"]',
    textNewLevel: '[data-testid="text-new-level"]',
  },
  inboundConfig: {
    whatsappSection: '[data-testid="section-whatsapp"]',
    telegramSection: '[data-testid="section-telegram"]',
    emailSection: '[data-testid="section-email"]',
  },
  apps: {
    page: '[data-testid="page-apps"]',
    search: '[data-testid="input-apps-search"]',
    card: (id: string) => `[data-testid="card-app-${id}"]`,
    tabConnected: '[data-testid="tab-apps-connected"]',
    connectedEmpty: '[data-testid="apps-connected-empty"]',
    noResults: '[data-testid="apps-no-results"]',
  },
  /** /connect/cloud (CloudConsentView) and a cloud's panel under Apps (LinkedPlatformsConfiguration) */
  clouds: {
    consentReady: '[data-testid="page-cloud-consent"] [data-testid="section-ready"]',
    signedInAs: '[data-testid="page-cloud-consent"] [data-testid="signed-in-as"]',
    connect: '[data-testid="page-cloud-consent"] [data-testid="btn-connect"]',
    linksTable: '[data-testid="page-config-platform-links"] [data-testid="section-links-table"]',
    linksEmpty: '[data-testid="page-config-platform-links"] [data-testid="section-empty"]',
    loadError: '[data-testid="page-config-platform-links"] [data-testid="alert-error"]',
    link: '[data-testid="item-platform-link"]',
    disconnect: '[data-testid="btn-disconnect"]',
  },
  assistants: {
    /** Gallery rendered by /ai/agents (and by /ai/instructions while AGENTS.ENABLED is on) */
    gallery: '[data-testid="section-assistant-gallery"]',
    builder: '[data-testid="section-assistant-builder"]',
    name: '[data-testid="input-assistant-name"]',
    nameError: '[data-testid="error-name"]',
    greeting: '[data-testid="input-assistant-greeting"]',
    /** Chat: "Talking to <name>" above a thread that uses an assistant */
    pinnedBanner: '[data-testid="banner-pinned-assistant"]',
    pinnedStop: '[data-testid="btn-pinned-assistant-stop"]',
    /** Chat: shown instead of the composer when no AI provider is set up */
    providerSetup: '[data-testid="state-provider-setup"]',
  },

  projects: {
    /** The search of one project: its field, the list under it, its rows by kind */
    searchField: '[data-testid="input-project-search"]',
    searchOpen: '[data-testid="btn-project-search"]',
    searchPanel: '[data-testid="panel-project-search"]',
    searchNothing: '[data-testid="text-project-search-nothing"]',
    searchHit: (kind: 'message' | 'item' | 'file' | 'chat') =>
      `[data-testid^="btn-project-search-${kind}-"]`,
    sidebarSection: '[data-testid="section-sidebar-projects"]',
    sidebarToggle: '[data-testid="btn-sidebar-projects-toggle"]',
    sidebarNew: '[data-testid="btn-sidebar-project-new"]',
    /** One `li` per project in the panel */
    sidebarList: '[data-testid="list-sidebar-projects"]',
    sidebarRowMenu: '[data-testid="btn-sidebar-project-menu"]',
    sidebarRowNewChat: '[data-testid="btn-sidebar-project-new-chat"]',
    sidebarRowDelete: '[data-testid="btn-sidebar-project-delete"]',
    sidebarRowPin: '[data-testid="btn-sidebar-project-pin"]',
    sidebarRowPinned: '[data-testid="icon-sidebar-project-pinned"]',
    /** The name in a row: two lines on a phone, one on a computer */
    sidebarRowName: '.project-row-name',
    /** Phone menu: the rest of a long list, and back to its first rows */
    sidebarShowAll: '[data-testid="btn-sidebar-projects-show-all"]',
    name: '[data-testid="text-project-name"]',
    page: '[data-testid="page-project"]',
    /** The first tab where the page is one column */
    tabChat: '[data-testid="tab-project-chat"]',
    tabFiles: '[data-testid="tab-project-files"]',
    tabChats: '[data-testid="tab-project-chats"]',
    tabAi: '[data-testid="tab-project-ai"]',
    tabPeople: '[data-testid="tab-project-people"]',
    people: '[data-testid="list-project-people"]',
    peopleGroups: '[data-testid="list-project-groups"]',
    invite: '[data-testid="btn-project-invite"]',
    inviteChats: '[data-testid="input-project-invite-chats"]',
    personRemove: '[data-testid="btn-project-person-remove"]',
    groupRemove: '[data-testid="btn-project-group-remove"]',
    leave: '[data-testid="btn-project-leave"]',
    from: '[data-testid="text-project-from"]',
    sidebarFrom: '[data-testid="text-sidebar-project-from"]',
    sidebarNewDot: '[data-testid="indicator-sidebar-project-new"]',
    filesShared: '[data-testid="text-project-files-shared"]',
    fileRow: '[data-testid^="item-project-file-"]',
    fileRemove: '[data-testid="btn-project-file-remove"]',
    chatAudience: '[data-testid="btn-project-chat-audience"]',
    chatShareToggle: '[data-testid="btn-project-chat-share-toggle"]',
    chatMenu: '[data-testid="menu-project-chats"]',
    lost: '[data-testid="panel-project-lost"]',
    lostTyped: '[data-testid="text-project-lost-typed"]',
    memoryRule: '[data-testid="text-project-memory-rule"]',
    /** Files tab: "New" and its entries */
    filesNew: '[data-testid="btn-project-files-new"]',
    filesNewUpload: '[data-testid="btn-project-files-new-upload"]',
    filesNewText: '[data-testid="btn-project-files-new-text"]',
    filesUploadInput: '[data-testid="input-project-files-upload"]',
    filesSearch: '[data-testid="input-project-files-search"]',
    filesEmpty: '[data-testid="text-project-files-empty"]',
    filesNoFile: '[data-testid="text-project-files-no-file"]',
    dropOverlay: '[data-testid="overlay-project-drop"]',
    addTextTitle: '[data-testid="input-project-source-text-title"]',
    addText: '[data-testid="input-project-source-text"]',
    addSubmit: '[data-testid="btn-project-add-source-submit"]',
    /** One `li` per file; `data-state` is reading, ready, failed or unread */
    fileItem: '[data-testid^="item-project-file-"]',
    fileSelect: '[data-testid="input-project-file-select"]',
    fileOpen: '[data-testid="btn-project-file-open"]',
    fileMeta: '[data-testid="text-project-file-meta"]',
    fileMove: '[data-testid="btn-project-file-move"]',
    /** "Move to …": a group, "Other", "New group …" */
    moveGroup: '[data-testid="btn-project-file-move-group"]',
    moveOther: '[data-testid="btn-project-file-move-other"]',
    moveNew: '[data-testid="btn-project-file-move-new"]',
    moveSelected: '[data-testid="btn-project-files-move-selected"]',
    selectionBar: '[data-testid="bar-project-files-selection"]',
    /** One section per group; `data-group` is its name, empty for "Other" */
    fileGroup: '[data-testid="section-project-file-group"]',
    fileGroupName: '[data-testid="text-project-file-group-name"]',
    fileGroupRename: '[data-testid="btn-project-file-group-rename"]',
    /** A mail opened from its row */
    filePreview: '[data-testid="modal-project-file-preview"]',
    filePreviewClose: '[data-testid="btn-project-file-preview-close"]',
    mailHead: '[data-testid="list-project-mail-head"]',
    mailBody: '[data-testid="text-project-mail-body"]',
    mailAttachment: '[data-testid="btn-project-mail-attachment"]',
    /** A web page or an SVG opens in the closed frame of the artifact panel */
    pageFrame: '[data-testid="artifact-frame"]',
    pageClose: '[data-testid="btn-artifact-close"]',
    newChat: '[data-testid="btn-project-new-chat"]',
    /** The chat beside the project's tabs (board on) */
    chatPane: '[data-testid="section-project-chat"]',
    /** The messages and the composer in it, without its head */
    chatArea: '[data-testid="section-project-chat"] [data-testid="section-chat-area"]',
    chatSwitch: '[data-testid="btn-project-chat-switch"]',
    chatSwitchNew: '[data-testid="btn-project-chat-new"]',
    /** Tasks and Calendar tabs (board on): one `li` per item; `data-state` is its state */
    tabOverview: '[data-testid="tab-project-overview"]',
    overviewCard: (key: 'confirm' | 'tasks' | 'dates' | 'costs' | 'decisions') =>
      `[data-testid="card-project-overview-${key}"]`,
    /** The status a model wrote, on top of the Overview */
    overviewStatus: '[data-testid="text-project-status"]',
    overviewProgress: '[data-testid="text-project-overview-progress"]',
    overviewAllTasks: '[data-testid="btn-project-overview-tasks-all"]',
    tabTasks: '[data-testid="tab-project-tasks"]',
    tabCalendar: '[data-testid="tab-project-calendar"]',
    boardItem: '[data-testid^="item-project-board-"]',
    confirmSource: '[data-testid^="group-project-confirm-"]',
    confirmAddAll: '[data-testid="btn-project-confirm-add-all"]',
    confirmRejectAll: '[data-testid="btn-project-confirm-reject-all"]',
    boardGroup: (key: string) => `[data-testid="group-project-items-${key}"]`,
    boardFilter: (key: string) => `[data-testid="btn-project-items-filter-${key}"]`,
    boardItemDone: '[data-testid="input-project-item-done"]',
    boardItemRemove: '[data-testid="btn-project-item-remove"]',
    /** The line on top of both tabs that adds a task or a date */
    quickInput: '[data-testid="input-project-quick"]',
    quickAdd: '[data-testid="btn-project-quick-add"]',
    quickStatus: '[data-testid="text-project-quick-status"]',
    quickProblem: '[data-testid="text-project-quick-problem"]',
    /** AI tab (board on): the notes the AI keeps in mind, and the instructions */
    aiPart: (key: 'memory' | 'instructions') => `[data-testid="btn-project-ai-${key}"]`,
    instructionsInput: '[data-testid="input-project-instructions"]',
    noteInput: '[data-testid="input-project-note"]',
    noteStatus: '[data-testid="text-project-note-status"]',
    noteSource: '[data-testid="text-project-note-source"]',
    noteEdit: '[data-testid="btn-project-note-edit"]',
    noteTitle: '[data-testid="input-project-note-title"]',
    noteSave: '[data-testid="btn-project-note-save"]',
    notesEmpty: '[data-testid="text-project-notes-empty"]',
    export: '[data-testid="btn-project-export"]',
    delete: '[data-testid="btn-project-delete"]',
    /** Composer: the project picker, its options and the link to the project page */
    chatPicker: '[data-testid="btn-chat-project"]',
    chatPickerOption: '[data-testid^="btn-chat-project-"]',
    chatPickerNone: '[data-testid="btn-chat-project-none"]',
    chatPickerOpen: '[data-testid="link-chat-project-open"]',
  },

  taskPrompts: {
    page: '[data-testid="page-config-task-prompts"]',
    overview: '[data-testid="section-task-prompts-overview"]',
    list: '[data-testid="section-task-prompts-list"]',
    cards: '[data-testid="section-task-prompt-cards"]',
    cardAny: '[data-testid^="card-prompt-"]',
    /** @deprecated retained as a hidden compat element for legacy automation; prefer `cardAny`. */
    promptSelect: '[data-testid="input-prompt-select"]',
    promptSearch: '[data-testid="input-prompt-search"]',
    filterAll: '[data-testid="filter-all"]',
    filterSystem: '[data-testid="filter-system"]',
    filterCustom: '[data-testid="filter-custom"]',
    statTotal: '[data-testid="stat-total"]',
    statSystem: '[data-testid="stat-system"]',
    statCustom: '[data-testid="stat-custom"]',
    noPromptsMatch: '[data-testid="text-no-prompts-match"]',
    btnClearFilters: '[data-testid="btn-clear-filters"]',
    promptHeader: '[data-testid="section-prompt-header"]',
    tabRouting: '[data-testid="tab-routing"]',
    tabPrompt: '[data-testid="tab-prompt"]',
    tabKnowledge: '[data-testid="tab-knowledge"]',
    tabDanger: '[data-testid="tab-danger"]',
    promptDetails: '[data-testid="section-prompt-details"]',
    promptConfig: '[data-testid="section-prompt-config"]',
    aiModel: '[data-testid="input-ai-model"]',
    rules: '[data-testid="input-rules"]',
    description: '[data-testid="input-description"]',
    content: '[data-testid="input-content"]',
    btnCreate: '[data-testid="btn-create-prompt"]',
    btnDelete: '[data-testid="btn-delete"]',
    cardForTopic: (topic: string) => `[data-testid="card-prompt-${topic}"]`,
    sectionDanger: '[data-testid="section-danger"]',
    createModal: '[data-testid="modal-task-prompt-create"]',
    inputNewTopic: '[data-testid="input-new-topic"]',
    inputNewName: '[data-testid="input-new-name"]',
    inputNewContent: '[data-testid="input-new-content"]',
    btnConfirmCreate: '[data-testid="btn-confirm-create"]',
    /** Header action on the editor of a custom prompt: turn it into a Saved Task */
    btnSaveAsTask: '[data-testid="btn-save-as-task"]',
  },
  savedPrompts: {
    page: '[data-testid="page-prompts"]',
    newBtn: '[data-testid="btn-prompt-new"]',
    form: '[data-testid="form-saved-prompt"]',
    nameInput: '[data-testid="input-saved-prompt-name"]',
    commandInput: '[data-testid="input-saved-prompt-command"]',
    bodyInput: '[data-testid="input-saved-prompt-body"]',
    saveBtn: '[data-testid="btn-saved-prompt-save"]',
    /** One row per saved prompt on /prompts */
    row: '[data-testid="row-saved-prompt"]',
    editBtn: '[data-testid="btn-saved-prompt-edit"]',
    deleteBtn: '[data-testid="btn-saved-prompt-delete"]',
  },
  savedTasks: {
    page: '[data-testid="page-saved-tasks"]',
    emptyState: '[data-testid="saved-tasks-empty"]',
    /** One card per task; rendered on /tasks and inline on the prompt editor */
    card: '[data-testid="saved-task-card"]',
    runNow: '[data-testid="btn-run-now"]',
    /** "Where the result goes" on the card: the run mails its reply to the owner */
    deliveryEmail: '[data-testid="btn-delivery-email"]',
    delete: '[data-testid="btn-delete-saved-task"]',
    /** Only rendered once the task has a chat (i.e. after it has run at least once) */
    showResults: '[data-testid="btn-show-results"]',
    viewRuns: '[data-testid="btn-view-runs"]',
    /** Run history list, visible after clicking "View runs" */
    runsList: '[data-testid="saved-task-runs"]',
    lastRun: '[data-testid="saved-task-last-run"]',
    btnNew: '[data-testid="btn-new-task"]',
    newModal: '[data-testid="modal-new-task"]',
    newName: '[data-testid="input-new-task-name"]',
    newInstruction: '[data-testid="input-new-task-instruction"]',
    newCreate: '[data-testid="btn-new-task-create"]',
  },
  pages: {
    chat: '[data-testid="page-chat"]',
    profile: '[data-testid="page-profile"]',
    statistics: '[data-testid="page-statistics"]',
    chats: '[data-testid="page-chats"]',
    aiAccounts: '[data-testid="page-ai-accounts"]',
    admin: '[data-testid="view-admin"]',
    people: '[data-testid="view-people"]',
    tools: '[data-testid="page-tools"]',
    featureStatus: '[data-testid="page-feature-status"]',
    setupStatus: '[data-testid="page-setup-status"]',
    capacity: '[data-testid="page-capacity"]',
    notFound: '[data-testid="page-not-found"]',
  },

  capacity: {
    navLink: '[data-testid="link-sidebar-v2-admin-capacity"]',
    summary: '[data-testid="text-capacity-summary"]',
    connectedTo: '[data-testid="text-connected-to"]',
    list: '[data-testid="list-capacity-servers"]',
    server: '[data-testid="item-capacity-server"]',
    serverName: '[data-testid="text-server-name"]',
    connectedHere: '[data-testid="text-connected-here"]',
    silentBadge: '[data-testid="badge-server-silent"]',
    reportingBadge: '[data-testid="badge-server-reporting"]',
    aiAnswersReading: '[data-testid="bar-ai-answers-reading"]',
    sizingHint: '[data-testid="text-sizing-hint"]',
    technical: '[data-testid="details-technical"]',
    place: '[data-testid="text-place"]',
    logCommand: '[data-testid="text-log-command"]',
    recentEvents: '[data-testid="btn-recent-events"]',
    eventsList: '[data-testid="list-server-events"]',
    eventsEmpty: '[data-testid="text-events-empty"]',
    eventItem: '[data-testid="item-server-event"]',
    helper: '[data-testid="item-capacity-helper"]',
    empty: '[data-testid="state-capacity-empty"]',
    unavailable: '[data-testid="state-capacity-unavailable"]',
    retry: '[data-testid="btn-capacity-retry"]',
    tab: (id: string) => `[data-testid="tab-capacity-${id}"]`,
    sizingGuide: '[data-testid="link-capacity-sizing-guide"]',
    requestsTable: '[data-testid="table-capacity-requests"]',
    requestsSort: '[data-testid="select-capacity-requests-sort"]',
    routeRow: '[data-testid="capacity-route-row"]',
    routeP95: '[data-testid="capacity-route-p95"]',
    slowRequest: '[data-testid="capacity-slow-request"]',
    slowTotal: '[data-testid="capacity-slow-total"]',
    slowLargest: '[data-testid="capacity-slow-largest"]',
    slowDetail: '[data-testid="capacity-slow-detail"]',
    slowId: '[data-testid="capacity-slow-id"]',
    partsLegend: '[data-testid="capacity-parts-legend"]',
    aiModelRow: '[data-testid="capacity-ai-model-row"]',
    aiSourceRow: '[data-testid="capacity-ai-source-row"]',
    toolRow: '[data-testid="capacity-tool-row"]',
    toolWaiting: '[data-testid="capacity-tool-waiting"]',
    approvalsLink: '[data-testid="link-capacity-approvals"]',
    outbound: '[data-testid="capacity-outbound"]',
    outboundSetting: '[data-testid="link-capacity-outbound-setting"]',
    outboundRow: '[data-testid="capacity-outbound-row"]',
    outboundState: '[data-testid="capacity-outbound-state"]',
    outboundAllow: '[data-testid="btn-capacity-outbound-allow"]',
    outboundRemove: '[data-testid="btn-capacity-outbound-remove"]',
  },

  featureStatus: {
    summary: '[data-testid="section-features-summary"]',
    modulesSection: '[data-testid="section-modules"]',
    moduleItem: '[data-testid="item-module"]',
    moduleStateBadge: '[data-testid="badge-module-state"]',
    moduleDocsLink: '[data-testid="link-module-docs"]',
    computeSection: '[data-testid="section-compute-status"]',
    computeStateLine: '[data-testid="compute-state-line"]',
    computeStatusPill: '[data-testid="compute-status-pill"]',
    computeRetry: '[data-testid="btn-compute-retry"]',
    computeConfigLink: '[data-testid="link-compute-config"]',
    schedulerSection: '[data-testid="section-scheduler-status"]',
    schedulerStateLine: '[data-testid="scheduler-state-line"]',
    schedulerDocsLink: '[data-testid="link-scheduler-docs"]',
    /** Admin rail/drawer hint while background jobs are stale */
    schedulerSidebarHint: '[data-testid="link-sidebar-v2-scheduler"]',
    servicesSection: '[data-testid="section-services"]',
    serviceItem: '[data-testid="item-service"]',
    serviceStateBadge: '[data-testid="badge-service-state"]',
    serviceProgress: '[data-testid="text-service-progress"]',
    serviceEffect: '[data-testid="text-service-effect"]',
    serviceCommand: '[data-testid="code-service-command"]',
    servicesNeedAttention: '[data-testid="text-services-need-attention"]',
    attentionItem: '[data-testid="item-needs-attention"]',
    readinessPill: '[data-testid="pill-service-readiness"]',
    readinessPillLabel: '[data-testid="pill-service-readiness-label"]',
    readinessPillShort: '[data-testid="pill-service-readiness-short"]',
  },
  people: {
    backToOperate: '[data-testid="link-people-back-operate"]',
    tabPolicies: '[data-testid="tab-policies"]',
    sectionPolicies: '[data-testid="section-policies"]',
    sectionPolicyDefaults: '[data-testid="section-policy-defaults"]',
    sectionPolicyLocks: '[data-testid="section-policy-locks"]',
    selectPolicyGroup: '[data-testid="select-policy-group"]',
    sectionPolicyFeatures: '[data-testid="section-policy-features"]',
    /** Policy key with dots as underscores, e.g. SAVEDTASKS_ENABLED. */
    selectPolicyFeature: (key: string) => `[data-testid="select-feature-${key}"]`,
    btnSavePolicies: '[data-testid="btn-save-policies"]',
    tabSignupCodes: '[data-testid="tab-signup-codes"]',
    tabAudit: '[data-testid="tab-audit"]',
    auditFilters: '[data-testid="audit-filters"]',
    auditToolCalls: '[data-testid="audit-filter-tool.executed"]',
    auditEmpty: '[data-testid="audit-empty"]',
    auditEmptyApprovals: '[data-testid="audit-empty-approvals"]',
    auditRow: '[data-testid="audit-row-what"]',
  },
  signupCodes: {
    section: '[data-testid="section-signup-codes"]',
    create: '[data-testid="btn-signup-code-create"]',
    modal: '[data-testid="modal-signup-code"]',
    labelInput: '[data-testid="input-signup-code-label"]',
    levelSelect: '[data-testid="select-signup-code-level"]',
    validitySelect: '[data-testid="select-signup-code-validity"]',
    maxUsesInput: '[data-testid="input-signup-code-max-uses"]',
    submit: '[data-testid="btn-signup-code-submit"]',
    plainCode: '[data-testid="text-signup-code-plain"]',
    done: '[data-testid="btn-signup-code-done"]',
    row: '[data-testid="item-signup-code"]',
    rowLabel: '[data-testid="text-signup-code-label"]',
    rowState: '[data-testid="text-signup-code-state"]',
    rowPrefix: '[data-testid="text-signup-code-prefix"]',
    rowFullCode: '[data-testid="text-signup-code-full"]',
    rowFacts: '[data-testid="text-signup-code-facts"]',
    revoke: '[data-testid="btn-signup-code-revoke"]',
    restore: '[data-testid="btn-signup-code-restore"]',
  },
  dialog: {
    panel: '[data-testid="modal-dialog"]',
    confirmBtn: '[data-testid="btn-dialog-confirm"]',
    cancelBtn: '[data-testid="btn-dialog-cancel"]',
    /** The third choice of useDialog().choose() */
    extraBtn: '[data-testid="btn-dialog-extra"]',
    /** The warning above the box to tick (useDialog `notice`) */
    notice: '[data-testid="dialog-notice"]',
    /** The box that holds confirm back (useDialog `acknowledge`) */
    acknowledge: '[data-testid="checkbox-dialog-acknowledge"]',
    /** Text input rendered by useDialog().prompt() */
    promptInput: '[data-testid="input-dialog-prompt"]',
    /** The panel while it or a control in it has focus. */
    panelWithFocus: '[data-testid="modal-dialog"]:focus-within',
  },
  /** ConfirmDialog.vue component (used by FilesView etc. — NOT useDialog()) */
  confirmDialog: {
    accept: '[data-testid="btn-confirm-accept"]',
    cancel: '[data-testid="btn-confirm-cancel"]',
  },
  profile: {
    inputEmail: '[data-testid="input-email"]',
    inputCurrentPassword: '[data-testid="input-current-password"]',
    inputNewPassword: '[data-testid="input-new-password"]',
    inputConfirmPassword: '[data-testid="input-confirm-password"]',
  },
  memories: {
    page: '[data-testid="page-memories"]',
    btnBack: '[data-testid="btn-memories-back"]',
    highlighted: '[data-memory-highlighted="true"]',
    btnCreate: '[data-testid="btn-memory-create"]',
    /** Rendered twice per memory (desktop row + mobile card) — filter visible */
    item: '[data-testid="item-memory"]',
    btnEdit: '[data-testid="btn-memory-edit"]',
    btnDelete: '[data-testid="btn-memory-delete"]',
    stateEmpty: '[data-testid="state-memories-empty"]',
    formModal: '[data-testid="modal-memory-form"]',
    /** Form dialog: switch to the AI-free advanced form */
    btnModeAdvanced: '[data-testid="btn-memory-mode-advanced"]',
    inputCategory: '[data-testid="input-memory-category"]',
    inputKey: '[data-testid="input-memory-key"]',
    inputValue: '[data-testid="input-memory-value"]',
    btnSave: '[data-testid="btn-memory-save"]',
    /** Chat: confirm a memory the user asked to forget */
    deleteModal: '[data-testid="modal-memory-delete"]',
    btnDeleteKeep: '[data-testid="btn-memory-delete-keep"]',
    btnDeleteConfirm: '[data-testid="btn-memory-delete-confirm"]',
    btnViewLongTerm: '[data-testid="btn-memories-view-long-term"]',
    sectionLongTerm: '[data-testid="section-long-term-memory"]',
    textLongTermIntro: '[data-testid="text-long-term-intro"]',
    btnLongTermSettings: '[data-testid="btn-long-term-settings"]',
    textLongTermServerOff: '[data-testid="text-long-term-server-off"]',
    textLongTermTotal: '[data-testid="text-long-term-total"]',
    itemLongTerm: '[data-testid="item-long-term-entry"]',
    btnLongTermOpen: '[data-testid="btn-long-term-open"]',
    textLongTermOpenUnavailable: '[data-testid="text-long-term-open-unavailable"]',
    btnLongTermDelete: '[data-testid="btn-long-term-delete"]',
    btnLongTermDeleteAll: '[data-testid="btn-long-term-delete-all"]',
    btnLongTermLoadMore: '[data-testid="btn-long-term-load-more"]',
    stateLongTermEmpty: '[data-testid="state-long-term-empty"]',
    btnLongTermEmptyAction: '[data-testid="btn-long-term-empty-action"]',
    stateLongTermLoading: '[data-testid="state-long-term-loading"]',
    stateLongTermError: '[data-testid="state-long-term-error"]',
    btnLongTermRetry: '[data-testid="btn-long-term-retry"]',
    btnLongTermFromOverlay: '[data-testid="btn-long-term-from-overlay"]',
    /** Overlay on /memories while the person has memories switched off */
    btnEnable: '[data-testid="btn-memories-enable"]',
    /** Settings → Chat: the person's own memories switch (label around the checkbox) */
    toggleEnabled: '[data-testid="toggle-memories-enabled"]',
    /** Under an answer: the memories that answer used ("N memories used") */
    sectionUsed: '[data-testid="section-used-memories"]',
    btnUsedToggle: '[data-testid="btn-used-memories-toggle"]',
    itemUsed: '[data-testid="item-used-memory"]',
    btnUsedEdit: '[data-testid="btn-used-memory-edit"]',
    btnUsedDelete: '[data-testid="btn-used-memory-delete"]',
  },
  /** UnsavedChangesBar.vue (profile & config pages) */
  unsavedBar: {
    save: '[data-testid="btn-unsaved-save"]',
  },
  tour: {
    popover: '.driver-popover',
    end: '[data-testid="btn-tour-end"]',
    pageHelp: '[data-testid="btn-page-help"]',
  },
  guest: {
    banner: '[data-testid="guest-banner"]',
    bannerSignup: '[data-testid="guest-banner-signup"]',
    bannerDismiss: '[data-testid="guest-banner-dismiss"]',
    tour: '[data-testid="btn-guest-tour"]',
    signupModal: '[data-testid="guest-signup-modal"]',
    modalRegister: '[data-testid="guest-modal-register"]',
    modalLogin: '[data-testid="guest-modal-login"]',
  },
  admin: {
    tabUsers: '[data-testid="tab-users"]',
    sectionUsers: '[data-testid="section-users"]',
    userSearch: '[data-testid="input-user-search"]',
    /** "Add user" form of People → Users */
    addUser: '[data-testid="btn-add-user"]',
    addUserEmail: '[data-testid="input-add-user-email"]',
    addUserPassword: '[data-testid="input-add-user-password"]',
    addUserSubmit: '[data-testid="btn-submit-add-user"]',
    /** Origin pill of a user row; `data-origin` holds the kind */
    userOrigin: '[data-testid="user-origin"]',
    /** The door under the origin pill: a sign-up method, the issuer, the integration */
    userOriginDoor: '[data-testid="user-origin-door"]',
    /** The sign-in provider under the origin pill */
    userOriginSignIn: '[data-testid="user-origin-sign-in"]',
    /** Origin filter above the users table */
    userOriginFilter: '[data-testid="select-user-origin"]',
    impersonateUser: (userId: number) => `[data-testid="btn-impersonate-user-${userId}"]`,
    /** Per-user level <select> — one row per user; also used as a stable row marker */
    userLevelSelect: (userId: number) => `[data-testid="select-user-level-${userId}"]`,
    /** Any user row's level <select> — count these to assert list size / search results */
    userLevelSelectAny: '[data-testid^="select-user-level-"]',
    /**
     * Empty-state copy after a completed users fetch with zero rows. Distinct
     * from the loading spinner, which unmounts the table (count of level
     * selects drops to 0 while the request is still in flight).
     */
    usersEmpty: '[data-testid="admin-users-empty"]',
    accountDoors: '[data-testid="account-doors"]',
    accountDoor: (id: string) => `[data-testid="account-door-${id}"]`,
    accountDoorSwitch: (id: string) => `[data-testid="account-door-${id}-switch"]`,
    accountDoorPeople: '[data-testid="account-door-operator-people"]',
    /** System configuration: the open tab's panel and the field a `?highlight=` rings. */
    configTab: (id: string) => `[data-testid="config-tab-${id}"]`,
    configFieldHighlighted: '[data-testid="config-field-highlighted"]',
  },
  impersonation: {
    banner: '[data-testid="banner-impersonation"]',
    bannerTarget: '[data-testid="banner-impersonation-target"]',
    bannerAdmin: '[data-testid="banner-impersonation-admin"]',
    exitBtn: '[data-testid="btn-impersonation-exit"]',
    ring: '[data-testid="impersonation-ring"]',
  },
  mailHandler: {
    list: '[data-testid="comp-mail-handler-list"]',
    config: '[data-testid="comp-mail-handler-config"]',
    createBtn: '[data-testid="btn-create-handler"]',
    handlerCard: (id: string) => `[data-testid="card-handler-${id}"]`,
    anyHandlerCard: '[data-testid^="card-handler-"]',
    handlerName: '[data-testid="text-handler-name"]',
    deleteBtn: (id: string) => `[data-testid="btn-delete-handler-${id}"]`,
    anyDeleteBtn: '[data-testid^="btn-delete-handler-"]',
    inputName: '[data-testid="input-handler-name"]',
    inputMailServer: '[data-testid="input-mail-server"]',
    inputPort: '[data-testid="input-port"]',
    inputProtocol: '[data-testid="input-protocol"]',
    inputSecurity: '[data-testid="input-security"]',
    inputUsername: '[data-testid="input-username"]',
    inputPassword: '[data-testid="input-password"]',
    inputSmtpServer: '[data-testid="input-smtp-server"]',
    inputSmtpPort: '[data-testid="input-smtp-port"]',
    inputSmtpSecurity: '[data-testid="input-smtp-security"]',
    inputSmtpUsername: '[data-testid="input-smtp-username"]',
    inputSmtpPassword: '[data-testid="input-smtp-password"]',
    inputFilterNew: '[data-testid="input-filter-new"]',
    sectionDepartments: '[data-testid="section-step-departments"]',
    btnAdd: '[data-testid="btn-add"]',
    inputDeptEmail: '[data-testid="input-dept-email"]',
    inputDeptRules: '[data-testid="input-dept-rules"]',
    btnNext: '[data-testid="btn-next"]',
    btnPrev: '[data-testid="btn-prev"]',
    btnSave: '[data-testid="btn-save"]',
    btnClose: '[data-testid="btn-close"]',
  },
  mcp: {
    page: '[data-testid="page-config-mcp-servers"]',
    list: '[data-testid="section-mcp-list"]',
    addBtn: '[data-testid="btn-mcp-add"]',
    editor: '[data-testid="section-mcp-editor"]',
    inputName: '[data-testid="input-mcp-name"]',
    inputUrl: '[data-testid="input-mcp-url"]',
    saveBtn: '[data-testid="btn-mcp-save"]',
    stateEmpty: '[data-testid="mcp-empty"]',
    /** One list entry per configured server; also a stable presence marker */
    serverRow: (id: number) => `[data-testid="mcp-server-${id}"]`,
    serverRowAny: '[data-testid^="mcp-server-"]',
    deleteServer: (id: number) => `[data-testid="btn-mcp-delete-${id}"]`,
    authMethod: (mode: 'none' | 'bearer' | 'oauth') => `[data-testid="radio-mcp-auth-${mode}"]`,
    authToken: '[data-testid="input-mcp-auth-token"]',
    oauthStatus: (id: number) => `[data-testid="mcp-oauth-status-${id}"]`,
    oauthDisconnect: (id: number) => `[data-testid="btn-mcp-oauth-disconnect-${id}"]`,
    signInHost: (id: number) => `[data-testid="mcp-sign-in-host-${id}"]`,
  },
  smartSearch: {
    openSidebar: '[data-testid="btn-sidebar-v2-search"]',
    openMobile: '[data-testid="btn-mobile-nav-search"]',
    modal: '[data-testid="modal-smart-search"]',
    panel: '[data-testid="panel-smart-search"]',
    input: '[data-testid="input-smart-search"]',
    group: (kind: string) => `[data-testid="group-smart-search-${kind}"]`,
    row: (kind: string) => `[data-testid="row-smart-search-${kind}"]`,
    result: (id: string) => `[data-result-id="${id}"]`,
    settingToggle: '[data-testid="btn-smart-search-setting-toggle"]',
    actionPane: '[data-testid="pane-smart-search-actions"]',
    action: (id: string) => `[data-testid="action-smart-search-${id}"]`,
    preview: '[data-testid="preview-smart-search"]',
  },
  toast: {
    item: '[data-testid="comp-notification-item"]',
    action: '[data-testid="btn-notification-action"]',
  },
} as const
