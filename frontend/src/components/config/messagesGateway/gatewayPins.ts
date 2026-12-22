import { computed, inject, provide, type ComputedRef, type InjectionKey } from 'vue'

/**
 * Settings the deployment's environment decides: the setting's name in the
 * status answer, and the variable that pins it. The settings panel provides
 * the map once, so each row locks itself without every section passing it on.
 */
type GatewayPins = ComputedRef<Record<string, string>>

const GATEWAY_PINS: InjectionKey<GatewayPins> = Symbol('gatewayPins')

export function provideGatewayPins(pins: GatewayPins): void {
  provide(GATEWAY_PINS, pins)
}

/** The variable that pins `setting`, or undefined while the page may change it. */
export function useGatewayPin(setting: () => string | undefined): ComputedRef<string | undefined> {
  const pins = inject(GATEWAY_PINS, undefined)

  return computed(() => {
    const name = setting()
    return name ? pins?.value[name] : undefined
  })
}
