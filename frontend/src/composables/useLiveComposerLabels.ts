import { computed, reactive, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * Copy of the composer's field and microphone button. In a live conversation the
 * field asks for a typed message and the microphone button is the mute switch.
 */
export function useLiveComposerLabels(
  liveCall: Ref<boolean>,
  liveMuted: Ref<boolean>,
  isMobile: Ref<boolean>,
  useWebSpeech: Ref<boolean>
) {
  const { t } = useI18n()

  const placeholder = computed(() => {
    if (liveCall.value) return t('chatInput.liveVoice.composerHint')
    return t(isMobile.value ? 'chatInput.placeholderShort' : 'chatInput.placeholder')
  })
  const mic = computed(() => {
    if (!liveCall.value) return t('chatInput.voice')
    return t(liveMuted.value ? 'chatInput.liveVoice.unmute' : 'chatInput.liveVoice.mute')
  })
  const micTitle = computed(() => {
    if (liveCall.value) return mic.value
    return t(useWebSpeech.value ? 'chatInput.voiceDictateBrowser' : 'chatInput.voiceDictate')
  })

  return reactive({ placeholder, mic, micTitle })
}
