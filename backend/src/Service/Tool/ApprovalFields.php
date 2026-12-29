<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Service\AgentTemplate\AgentPublishReview;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a call was given, one entry per value, for the person who approves it:
 * the approval card, the Approvals page and the mails about it.
 *
 * It reads the masked copy on the row ({@see ApprovalArgsRedactor}), so rows
 * of any age have it and nothing shows that the row hides. A built-in action
 * has its field names in the `approvals` catalog; a name the catalog misses,
 * and every field of any other tool, shows as it is. Nothing is left out but
 * the empty fields of a built-in action, the internal number of a file that is
 * named next to it, and the one-line overview of events that are all listed.
 */
final readonly class ApprovalFields
{
    private const NAME_KEY = 'approval.field.';
    /** A name that differs for one action: `language` is what a script is written in. */
    private const NAME_OF_ACTION_KEY = 'approval.field_of.%s.%s';
    /** "Event 2 · Title" */
    private const INSIDE = ' · ';
    private const OVERVIEW = 'summary';
    /** What the overview of a calendar action sums up. */
    private const LISTED = ['events', 'entries'];

    public function __construct(
        private TranslatorInterface $translator,
        private ApprovalActionName $names,
    ) {
    }

    /**
     * Null where the row holds no arguments to name: a tool without any, and
     * an agent to publish, whose preview is its name.
     *
     * @return list<array{name: string, label: string, values: list<string>}>|null
     */
    public function of(Approval $approval, string $locale): ?array
    {
        $args = self::args($approval);
        if ([] !== array_filter(self::LISTED, static fn (string $list): bool => [] !== ($args[$list] ?? []))
            && $this->names->isBuiltIn($approval->getTool())) {
            unset($args[self::OVERVIEW]);
        }

        return [] === $args ? null : $this->read($args, $approval->getTool(), $locale);
    }

    /** The approval in one line: its action and the first things it was given. */
    public function line(Approval $approval, string $locale): string
    {
        $args = self::args($approval);
        if ([] === $args) {
            [, $details] = ApprovalArgsRedactor::parts((string) $approval->getPreview());
        } else {
            $flat = array_filter($args, static fn (mixed $value): bool => !self::holdsMore($value));
            $parts = [];
            foreach ($this->read($flat, $approval->getTool(), $locale) as $field) {
                if ([] !== $field['values']) {
                    $parts[] = $field['label'].': '.implode(', ', $field['values']);
                }
            }
            $summedUp = isset($args[self::OVERVIEW]) && $this->names->isBuiltIn($approval->getTool());
            if (count($parts) > ApprovalArgsRedactor::LINE_PARTS || (count($flat) < count($args) && !$summedUp)) {
                $parts = [...array_slice($parts, 0, ApprovalArgsRedactor::LINE_PARTS), ApprovalArgsRedactor::MORE];
            }
            $details = implode(', ', $parts);
        }
        $name = $this->names->ofStored($approval, $locale);

        return trim((string) preg_replace('/\s+/u', ' ', '' === $details ? $name : $name.ApprovalArgsRedactor::TITLE_END.$details));
    }

    /** @return array<string, mixed> */
    private static function args(Approval $approval): array
    {
        if (AgentPublishReview::TOOL === $approval->getTool()) {
            return [];
        }
        $args = $approval->getArgs() ?? [];
        unset($args[Approval::ARGS_RESOLVED_REQUEST], $args[Approval::ARGS_SEALED]);

        return $args;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return list<array{name: string, label: string, values: list<string>}>
     */
    private function read(array $args, string $tool, string $locale): array
    {
        $builtIn = $this->names->isBuiltIn($tool);
        $label = fn (string $name): string => $builtIn ? $this->name($name, $tool, $locale) : $name;
        $fields = [];
        foreach ($args as $name => $value) {
            if ($builtIn && ApprovalArgsRedactor::isNamedNextToIt((string) $name, $args)) {
                continue;
            }
            array_push($fields, ...self::flat($value, (string) $name, $label((string) $name), $label));
        }
        if (!$builtIn) {
            return $fields;
        }

        return array_values(array_filter($fields, static fn (array $field): bool => [] !== $field['values']));
    }

    /**
     * @param \Closure(string): string $label
     *
     * @return list<array{name: string, label: string, values: list<string>}>
     */
    private static function flat(mixed $value, string $name, string $shown, \Closure $label): array
    {
        $value = is_object($value) ? get_object_vars($value) : $value;
        if (!self::holdsMore($value)) {
            $texts = array_map(self::text(...), array_values((array) $value));

            return [['name' => $name, 'label' => $shown, 'values' => array_values(array_filter($texts, static fn (string $text): bool => '' !== $text))]];
        }
        $fields = [];
        $isList = array_is_list($value);
        foreach ($value as $key => $item) {
            $itemShown = $isList ? $shown.' '.((int) $key + 1) : $shown.self::INSIDE.$label((string) $key);
            array_push($fields, ...self::flat($item, $name.'.'.$key, $itemShown, $label));
        }

        return $fields;
    }

    /**
     * Whether a value needs a line for each thing in it: anything but a single
     * value, a list of single values and an empty list.
     *
     * @phpstan-assert-if-true non-empty-array<array-key, mixed> $value
     */
    private static function holdsMore(mixed $value): bool
    {
        $value = is_object($value) ? get_object_vars($value) : $value;

        return is_array($value) && (!array_is_list($value) || [] !== array_filter($value, static fn (mixed $item): bool => is_array($item) || is_object($item)));
    }

    private static function text(mixed $value): string
    {
        if (is_string($value)) {
            return '' === trim($value) ? '' : $value;
        }

        return null === $value ? '' : (string) json_encode($value);
    }

    private function name(string $name, string $tool, string $locale): string
    {
        foreach ([sprintf(self::NAME_OF_ACTION_KEY, $tool, $name), self::NAME_KEY.$name] as $key) {
            $label = $this->translator->trans($key, [], 'approvals', $locale);
            if ($key !== $label) {
                return $label;
            }
        }

        return $name;
    }
}
