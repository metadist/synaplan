/** Anything a model picker lists: the provider it runs on and its display name. */
export interface ProviderNamed {
  service: string
  name: string
}

export interface ProviderGroup<T extends ProviderNamed> {
  service: string
  models: T[]
}

const collator = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true })

/** Provider first, then model name, so one provider's models sit together. */
export function compareProviderThenName(a: ProviderNamed, b: ProviderNamed): number {
  return collator.compare(a.service, b.service) || collator.compare(a.name, b.name)
}

export function sortByProvider<T extends ProviderNamed>(models: readonly T[]): T[] {
  return [...models].sort(compareProviderThenName)
}

/** The models in provider order, one group per provider, for an `<optgroup>` per provider. */
export function groupByProvider<T extends ProviderNamed>(
  models: readonly T[]
): ProviderGroup<T>[] {
  const groups: ProviderGroup<T>[] = []
  for (const model of sortByProvider(models)) {
    const last = groups.at(-1)
    if (last && collator.compare(last.service, model.service) === 0) {
      last.models.push(model)
    } else {
      groups.push({ service: model.service, models: [model] })
    }
  }
  return groups
}
