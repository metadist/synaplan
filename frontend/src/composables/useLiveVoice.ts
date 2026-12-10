import { computed, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { getNativePlatform } from '@/services/api/nativeRuntime'
import {
  endLiveVoiceSession,
  fetchLiveVoiceOptions,
  isBudgetError,
  liveCostBudget,
  setLiveVoiceConsent,
  startLiveVoiceSession,
  type LiveVoiceCostBudget,
  type LiveVoiceModel,
  type LiveVoiceOptions,
} from '@/services/api/liveVoiceApi'
import {
  openLiveVoiceAudio,
  type LiveVoiceArtifact,
  type LiveVoiceAudioSession,
} from '@/services/liveVoice/audio'
import { createArtifactShownTracker } from '@/services/liveVoice/artifactShown'
import { followLiveCall } from '@/services/liveVoice/callState'
import { whileCurrent } from '@/services/liveVoice/handlers'
import { noteLiveAnswer } from '@/services/liveVoice/answers'
import { dropTakenBackTurn } from '@/services/liveVoice/takenBack'
import { bindTyped, createTypedTurns, showTyped } from '@/services/liveVoice/typedTurns'
import { LIVE_MIC_CONSTRAINTS } from '@/services/liveVoice/micGuard'
import { keepScreenAwake } from '@/services/liveVoice/wakeLock'
import { createRedialBudget } from '@/services/liveVoice/redial'
import { liveVoiceSocketUrl } from '@/services/liveVoice/socket-url'
import { openDirectVoice } from '@/services/liveVoice/webrtc'
import { voiceCompany } from '@/services/liveVoice/company'
import { liveCueForTransition, playLiveCue } from '@/services/liveVoice/cues'
import { nextLivePhase, type LivePhase } from '@/services/liveVoice/machine'
import { resolveLiveVoice } from '@/services/liveVoice/preferences'
import {
  liveEndReason,
  liveErrorReason,
  liveTerminalAction,
  liveTerminalActionKey,
  liveTerminalMessageKey,
  type LiveEndReason,
  type LiveTerminalAction,
} from '@/services/liveVoice/terminal'
import { useChatsStore } from '@/stores/chats'
import { useConfigStore } from '@/stores/config'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useMediaJobsStore } from '@/stores/mediaJobs'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'

const CONNECT_MS = 15_000

/** The orb reads the level often. Faster than this only re-renders the chat. */
const LEVEL_MS = 100

export function useLiveVoice(onBudget: (budget: LiveVoiceCostBudget) => void) {
  const { t, locale } = useI18n()
  const { error: notifyError } = useNotification()
  const chats = useChatsStore()
  const history = useHistoryStore()
  const incognito = useIncognitoStore()
  const mediaJobs = useMediaJobsStore()
  const taximeter = useUsageTaximeterStore()

  const phase = ref<LivePhase>('idle')
  const options = ref<LiveVoiceOptions | null>(null)
  const consentOpen = ref(false)
  const reason = ref<LiveEndReason>('provider_error')
  const muted = ref(false)
  const micInterrupted = ref(false)
  const redialing = ref(false)
  const level = ref(0)
  const outLevel = ref(0)
  const secondsLeft = ref<number | null>(null)
  const activeModel = ref<LiveVoiceModel | null>(null)
  const budgetWarn = ref(false)
  const budgetWrap = ref(false)
  let audio: LiveVoiceAudioSession | null = null
  const shownArtifacts = createArtifactShownTracker(history, () => audio)
  const typed = createTypedTurns({
    session: () => audio,
    show: (text, files, bubble) =>
      showTyped(history, incognito.active, text, files, spokenLocalIds, bubble),
    bind: (localId, messageId) => bindTyped(history, localId, messageId),
    refused: (why) => notifyError(t(`chatInput.liveVoice.typed.${why}`)),
  })
  let mic: MediaStream | null = null
  let audioContext: AudioContext | null = null
  let captureAbort: AbortController | null = null
  let releaseScreen: (() => void) | null = null
  const dials = createRedialBudget()
  let connected = false
  let sessionId: number | null = null
  let sessionChatId: number | null = null
  let adoptingChat = false
  let connectTimer: ReturnType<typeof setTimeout> | undefined
  let starting = false
  let consentSaving = false
  let ignoreClose = false
  let lastLevelAt = 0
  let liveRun = 0
  const liveTurns: { user?: string; assistant?: string } = {}
  let spokenLocalIds = new Set<string>()

  const active = computed(() => phase.value !== 'idle')
  followLiveCall(phase)
  const company = computed(() =>
    voiceCompany(activeModel.value?.provider ?? defaultModel()?.provider ?? '')
  )
  const terminalAction = computed<LiveTerminalAction>(() => liveTerminalAction(reason.value))

  function defaultModel(): LiveVoiceModel | undefined {
    const models = options.value?.models ?? []
    return models.find((model) => model.id === options.value?.defaultModelId) ?? models[0]
  }

  function apply(event: Parameters<typeof nextLivePhase>[1]) {
    phase.value = nextLivePhase(phase.value, event)
  }

  async function loadOptions(): Promise<void> {
    options.value = await fetchLiveVoiceOptions()
    secondsLeft.value = options.value.estimatedSecondsLeft ?? null
    activeModel.value = defaultModel() ?? null
  }

  function fail(next: LiveEndReason, extraId: number | null = null) {
    const id = sessionId ?? extraId
    sessionId = null
    reason.value = next
    apply({ type: 'fail' })
    teardown()
    publishSpokenIds()
    if (id !== null) void endLiveVoiceSession(id, 'provider_error').catch(() => undefined)
  }

  /** Dials a dropped call again in the same chat; MAX_REDIALS tries in a row, then it is lost. */
  function redial(extraId: number | null = null): boolean {
    if (!dials.left()) return false
    const id = sessionId ?? extraId
    sessionId = null
    liveRun += 1
    teardown()
    publishSpokenIds()
    if (id !== null) void endLiveVoiceSession(id, 'provider_error').catch(() => undefined)
    redialing.value = true
    apply({ type: 'start' })
    holdScreen()
    dials.later(() => void begin())
    return true
  }

  function publishSpokenIds(): void {
    const chatId = sessionChatId
    const spoken = [...spokenLocalIds]
    if (chatId === null || spoken.length === 0) return
    void history.adoptSpokenIds(chatId, spoken)
  }

  function closeLiveTurns() {
    for (const role of ['user', 'assistant'] as const) {
      const id = liveTurns[role]
      if (!id) continue
      const message = history.messages.find((item) => item.id === id)
      const part = message?.parts.find((item) => item.type === 'text')
      const text = part?.content ?? ''
      history.finishStreamingMessage(id)
      delete liveTurns[role]
      if (text.trim() !== '') noteSavedTurn(role, text)
    }
  }

  function showTurn(role: 'user' | 'assistant', text: string, final: boolean, answer = false) {
    dials.turnArrived()
    if (incognito.active || dropTakenBackTurn(liveTurns, role, text, history.removeMessage)) return
    const id = liveTurns[role] ?? history.addStreamingMessage(role)
    spokenLocalIds.add(id)
    if (answer) noteLiveAnswer(id)
    history.updateStreamingMessage(id, text)
    if (final) {
      history.finishStreamingMessage(id)
      delete liveTurns[role]
      noteSavedTurn(role, text)
    } else {
      liveTurns[role] = id
    }
  }

  /** A stored row belongs to the call's chat; another open chat must not show it. */
  async function showArtifact(artifact: LiveVoiceArtifact): Promise<void> {
    if (artifact.messageId !== undefined && chats.activeChatId !== sessionChatId) return
    shownArtifacts.track(artifact, await history.insertSpokenArtifact(artifact))
    if (artifact.state === 'running' && !incognito.active) void mediaJobs.loadActive()
  }

  function noteSavedTurn(role: 'user' | 'assistant', text: string) {
    const chatId = sessionChatId ?? chats.activeChatId
    if (chatId === null || incognito.active) return
    const trimmed = text.trim()
    const preview = trimmed.length > 30 ? `${trimmed.slice(0, 30)}…` : trimmed
    chats.bumpChatActivity(chatId, {
      firstMessagePreview: role === 'user' && preview !== '' ? preview : undefined,
    })
  }

  async function adoptSpokenChat(chatId: number | null | undefined): Promise<void> {
    if (typeof chatId !== 'number') {
      sessionChatId = chats.activeChatId
      return
    }
    sessionChatId = chatId
    if (chatId === chats.activeChatId && chats.chats.some((chat) => chat.id === chatId)) return
    adoptingChat = true
    try {
      if (!chats.chats.some((chat) => chat.id === chatId)) await chats.loadChats()
      if (chats.activeChatId !== chatId) chats.setActiveChat(chatId)
    } finally {
      adoptingChat = false
    }
  }

  function refreshSpokenChat() {
    if (incognito.active || sessionChatId === null) return
    void chats.loadChats()
  }

  function liveRunIs(run: number): boolean {
    return run === liveRun
  }

  function stopStream(stream: MediaStream | null | undefined): void {
    stream?.getTracks().forEach((track) => track.stop())
  }

  function dropSession(id: number | null): void {
    if (id === null) return
    void endLiveVoiceSession(id, 'user_end').catch(() => undefined)
  }

  /** Stops the microphone and the socket, including a call that is still connecting. */
  function releaseCapture(): void {
    captureAbort?.abort()
    captureAbort = null
    stopStream(mic)
    mic = null
    const context = audioContext
    audioContext = null
    if (context && context.state !== 'closed') context.close().catch(() => undefined)
  }

  function holdScreen(): void {
    releaseScreen?.()
    releaseScreen = keepScreenAwake()
  }

  function teardown() {
    clearTimeout(connectTimer)
    shownArtifacts.stop()
    typed.reset()
    dials.cancel()
    closeLiveTurns()
    const current = audio
    audio = null
    current?.close()
    releaseCapture()
    releaseScreen?.()
    releaseScreen = null
    micInterrupted.value = false
    level.value = 0
    outLevel.value = 0
    refreshSpokenChat()
  }

  async function allowConsent(): Promise<void> {
    if (consentSaving || starting) return
    consentSaving = true
    try {
      await setLiveVoiceConsent(true)
    } catch {
      notifyError(t('chatInput.liveVoice.consentFailed'))
      return
    } finally {
      consentSaving = false
    }
    if (options.value) options.value = { ...options.value, consentGiven: true }
    consentOpen.value = false
    await begin()
  }

  function declineConsent() {
    consentOpen.value = false
  }

  async function press(): Promise<void> {
    if (starting || phase.value !== 'idle') return
    try {
      await loadOptions()
    } catch {
      fail('provider_error')
      return
    }
    const current = options.value
    if (!current?.available) {
      fail(current?.reason === 'not_configured' ? 'admin_disabled' : 'provider_error')
      return
    }
    if (current.budgetExhausted) {
      const budget = liveCostBudget(current.costBudget)
      if (budget) onBudget(budget)
      else fail('limit_budget')
      return
    }
    if (!current.consentGiven) {
      consentOpen.value = true
      return
    }
    await begin()
  }

  async function begin(): Promise<void> {
    if (starting) return
    starting = true
    ignoreClose = false
    muted.value = false
    budgetWarn.value = false
    budgetWrap.value = false
    const run = ++liveRun
    spokenLocalIds = new Set()
    captureAbort?.abort()
    const controller = new AbortController()
    captureAbort = controller
    const context = new AudioContext()
    audioContext = context
    const resumed = context.resume()
    const micPromise = navigator.mediaDevices.getUserMedia(LIVE_MIC_CONSTRAINTS).then((stream) => {
      if (!liveRunIs(run)) stopStream(stream)
      else mic = stream
      return stream
    })
    let openedSessionId: number | null = null
    apply({ type: 'start' })
    holdScreen()
    armConnectTimer(run, () => openedSessionId)
    try {
      await micPromise
      if (!liveRunIs(run) || mic === null) return
      // A redial has no tap behind it. The context may then start only once the microphone runs.
      await Promise.race([resumed, context.resume()])
      if (!liveRunIs(run)) return
      const model = defaultModel()
      const listed = model?.voices ?? []
      const voice = model
        ? resolveLiveVoice(model.id ?? null, model.provider ?? '', listed, model.voice ?? '')
        : ''
      const session = await startLiveVoiceSession({
        chatId: chats.activeChatId,
        modelId: model?.id ?? null,
        voice: voice || undefined,
        language: String(locale.value || 'en'),
        client: getNativePlatform(),
        incognito: incognito.active,
        ...(incognito.active ? { useSavedContext: incognito.useSavedContext } : {}),
      })
      openedSessionId = session.sessionId
      if (!liveRunIs(run)) return
      await adoptSpokenChat(session.chatId)
      if (!liveRunIs(run)) return
      const inRate = session.audio?.inRate
      const outRate = session.audio?.outRate
      if (inRate === undefined || outRate === undefined) {
        throw new Error('audio')
      }
      sessionId = session.sessionId
      activeModel.value = model ?? null
      secondsLeft.value = session.allowedSeconds ?? null
      const handlers = whileCurrent(() => liveRunIs(run), {
        onReady: () => {
          clearTimeout(connectTimer)
          redialing.value = false
          connected = true
          apply({ type: 'ready' })
        },
        onState: (state) => apply({ type: 'state', state }),
        onTranscript: showTurn,
        onStored: (role, messageId, text) => history.claimSpokenMessage(role, messageId, text),
        onTyped: typed.onFrame,
        onReply: (details) => history.attachSpokenReply(details),
        onArtifact: (artifact) => void showArtifact(artifact),
        onPlaybackIdle: () => apply({ type: 'audio_idle' }),
        onInterrupted: () => {
          outLevel.value = 0
          apply({ type: 'interrupted' })
        },
        onWrapUp: () => {
          budgetWrap.value = true
          muted.value = true
          audio?.setMuted(true)
          apply({ type: 'wrap_up' })
        },
        onEnded: (next) => {
          if (dials.takeDrop(liveEndReason(next), connected) && redial()) return
          reason.value = liveEndReason(next)
          apply({ type: 'ended' })
          teardown()
          publishSpokenIds()
        },
        onUsage: (left) => {
          if (left !== null) secondsLeft.value = left
          void taximeter.loadSummary()
        },
        onWarn: (left) => {
          budgetWarn.value = true
          secondsLeft.value = left
        },
        onLevel: (value) => {
          if (levelDue()) level.value = value
        },
        onOutLevel: (value) => {
          if (levelDue()) outLevel.value = value
        },
        onAudioOut: () => apply({ type: 'audio' }),
        onMicInterrupted: (interrupted) => {
          micInterrupted.value = interrupted
        },
        onSocketClosed: () => {
          if (ignoreClose || phase.value === 'ended' || phase.value === 'idle') return
          if (!connected || !redial()) fail('network_lost')
        },
      })
      const wsUrl = liveVoiceSocketUrl(session.wsUrl, window.location, useConfigStore().apiBaseUrl)
      const opened =
        session.transport === 'webrtc'
          ? await openDirectVoice({ context, mic, wsUrl, handlers, signal: controller.signal })
          : await openLiveVoiceAudio({
              context,
              mic,
              wsUrl,
              inRate,
              outRate,
              handlers,
              signal: controller.signal,
            })
      if (!liveRunIs(run)) {
        opened.close()
        return
      }
      audio = opened
    } catch (error) {
      if (!liveRunIs(run)) return
      stopStream(mic)
      if (audioContext && audioContext.state !== 'closed') {
        audioContext.close().catch(() => undefined)
      }
      if (isBudgetError(error)) {
        const budget = liveCostBudget(options.value?.costBudget)
        phase.value = 'idle'
        teardown()
        if (budget) onBudget(budget)
        else fail('limit_budget', openedSessionId)
      } else if (!redialing.value || !redial(openedSessionId)) {
        fail(redialing.value ? 'network_lost' : liveErrorReason(error), openedSessionId)
      }
    } finally {
      if (!liveRunIs(run)) {
        if (sessionId === openedSessionId) sessionId = null
        dropSession(openedSessionId)
      }
      starting = false
    }
  }

  /** The whole handshake, including the microphone prompt, has a limit. */
  function armConnectTimer(run: number, sessionOf: () => number | null): void {
    clearTimeout(connectTimer)
    connectTimer = setTimeout(() => {
      if (!liveRunIs(run) || phase.value !== 'connecting') return
      liveRun += 1
      captureAbort?.abort()
      fail('provider_error', sessionOf())
    }, CONNECT_MS)
  }

  function levelDue(): boolean {
    const now = performance.now()
    if (now - lastLevelAt < LEVEL_MS) return false
    lastLevelAt = now
    return true
  }

  function returnToComposer(): void {
    phase.value = 'idle'
    redialing.value = false
    dials.reset()
    connected = false
    sessionId = null
    sessionChatId = null
    budgetWarn.value = false
    budgetWrap.value = false
  }

  async function end() {
    liveRun += 1
    ignoreClose = true
    audio?.sendEnd()
    const id = sessionId
    teardown()
    publishSpokenIds()
    reason.value = 'user_end'
    returnToComposer()
    if (id !== null) {
      try {
        await endLiveVoiceSession(id, 'user_end')
      } catch {
        // The socket close still ends the row on the server.
      }
    }
  }

  function toggleMute() {
    muted.value = !muted.value
    audio?.setMuted(muted.value)
  }

  function dismiss() {
    liveRun += 1
    teardown()
    returnToComposer()
  }

  watch(phase, (next, previous) => {
    const cue = liveCueForTransition(previous, next, reason.value)
    if (cue) playLiveCue(cue)
  })

  watch(
    () => chats.activeChatId,
    (next, previous) => {
      if (
        !adoptingChat &&
        previous !== undefined &&
        next !== previous &&
        phase.value !== 'idle' &&
        phase.value !== 'ended'
      ) {
        void end()
      }
    }
  )

  onUnmounted(() => {
    liveRun += 1
    if (phase.value !== 'idle' && phase.value !== 'ended') void end()
    else teardown()
  })

  return {
    phase,
    active,
    options,
    consentOpen,
    reason,
    muted,
    micInterrupted,
    redialing,
    level,
    outLevel,
    secondsLeft,
    activeModel,
    budgetWarn,
    budgetWrap,
    company,
    terminalAction,
    terminalMessageKey: computed(() => liveTerminalMessageKey(reason.value)),
    terminalActionKey: computed(() => liveTerminalActionKey(terminalAction.value)),
    loadOptions,
    press,
    allowConsent,
    declineConsent,
    end,
    toggleMute,
    dismiss,
    typing: typed.typing,
    sendTyped: typed.send,
  }
}
