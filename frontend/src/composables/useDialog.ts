import { ref } from 'vue'
import { i18n } from '@/i18n/instance'

export type DialogChoice = 'confirm' | 'extra'

export interface DialogOptions {
  title: string
  message: string
  type?: 'confirm' | 'prompt' | 'alert' | 'choice'
  confirmText?: string
  cancelText?: string
  extraText?: string
  placeholder?: string
  defaultValue?: string
  danger?: boolean
  /** Prompt uses a multiline field. Enter inserts a line; confirm is the button. */
  multiline?: boolean
  /** A box to tick before confirm can be pressed, with this label. */
  acknowledge?: string
  /** A warning shown above that box. */
  notice?: string
}

export interface DialogState extends DialogOptions {
  isOpen: boolean
  /** The box of `acknowledge` is ticked. */
  acknowledged?: boolean
  resolve?:
    | ((value: boolean) => void)
    | ((value: string | null) => void)
    | ((value: DialogChoice | null) => void)
    | (() => void)
  reject?: () => void
}

// Default button labels follow the current UI language when the caller passes none.
const t = (key: string): string => i18n.global.t(key)

const dialog = ref<DialogState>({
  isOpen: false,
  title: '',
  message: '',
  type: 'confirm',
})

export const useDialog = () => {
  const confirm = (options: Omit<DialogOptions, 'type'>): Promise<boolean> => {
    return new Promise((resolve) => {
      dialog.value = {
        ...options,
        type: 'confirm',
        isOpen: true,
        confirmText: options.confirmText || t('common.confirm'),
        cancelText: options.cancelText || t('common.cancel'),
        resolve: (value: boolean) => {
          dialog.value.isOpen = false
          resolve(value)
        },
      }
    })
  }

  const prompt = (options: Omit<DialogOptions, 'type'>): Promise<string | null> => {
    return new Promise((resolve) => {
      dialog.value = {
        ...options,
        type: 'prompt',
        isOpen: true,
        confirmText: options.confirmText || t('common.ok'),
        cancelText: options.cancelText || t('common.cancel'),
        resolve: (value: string | null) => {
          dialog.value.isOpen = false
          resolve(value)
        },
      }
    })
  }

  const alert = (options: Omit<DialogOptions, 'type' | 'cancelText'>): Promise<void> => {
    return new Promise((resolve) => {
      dialog.value = {
        ...options,
        type: 'alert',
        isOpen: true,
        confirmText: options.confirmText || t('common.ok'),
        resolve: () => {
          dialog.value.isOpen = false
          resolve()
        },
      }
    })
  }

  const choose = (options: Omit<DialogOptions, 'type'>): Promise<DialogChoice | null> => {
    return new Promise((resolve) => {
      dialog.value = {
        ...options,
        type: 'choice',
        isOpen: true,
        confirmText: options.confirmText || t('common.confirm'),
        cancelText: options.cancelText || t('common.cancel'),
        resolve: (value: DialogChoice | null) => {
          dialog.value.isOpen = false
          resolve(value)
        },
      }
    })
  }

  const close = () => {
    const resolve = dialog.value.resolve
    if (resolve) {
      if (dialog.value.type === 'confirm') {
        ;(resolve as (value: boolean) => void)(false)
      } else if (dialog.value.type === 'prompt') {
        ;(resolve as (value: string | null) => void)(null)
      } else if (dialog.value.type === 'choice') {
        ;(resolve as (value: DialogChoice | null) => void)(null)
      }
    }
    dialog.value.isOpen = false
  }

  return {
    dialog,
    confirm,
    prompt,
    alert,
    choose,
    close,
  }
}
