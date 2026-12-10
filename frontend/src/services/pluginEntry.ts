export interface PluginEntryModule {
  default?: { mount?: (el: HTMLElement, ctx: Record<string, unknown>) => void }
}

/** Loads a plugin's ES module entry from its assets; a module of its own so tests can replace it. */
export function importPluginEntry(url: string): Promise<PluginEntryModule> {
  return import(/* @vite-ignore */ url)
}
