import { useI18n } from 'vue-i18n'
import { partnerRefusalCode } from '@/services/api/salesPartnersApi'

/**
 * Turns a refused partner change into a sentence in the person's language.
 * The server answers with a code (`PARTNER_PAUSED`, ...) and an English text;
 * the text is never shown. A failure without a known code gets the generic
 * sentence.
 */
export function usePartnerRefusal(): (err: unknown) => string {
  const { t, te } = useI18n()

  return (err: unknown): string => {
    const code = partnerRefusalCode(err)
    if (code?.startsWith('PARTNER_')) {
      const key = `salesPartners.refusal.${code}`
      if (te(key)) {
        return t(key)
      }
    }
    return t('salesPartners.refusal.generic')
  }
}
