<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Service\Chat\Loop\ChatRunNotion;
use App\Service\Multitask\Plan\Capability;
use App\Service\Tool\Source\SkillToolSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a person calls an action that asks for approval, for the mails about
 * it. `useApprovalAction` names the built-in actions the same way in the web app.
 *
 * A built-in action has its name in the mail catalog; every other tool brings
 * its own title. The tool's internal name (`skill:email_me`, `mcp:17:search`)
 * is never shown as it is.
 */
final readonly class ApprovalActionName
{
    /** Names of the built-in actions, by the tool's internal name. */
    private const CATALOG_KEY = 'email.approval_request.action.';
    private const UNNAMED_KEY = 'email.approval_request.unnamed_tool';
    /** The title of a skill is its capability code, not a name. */
    private const SKILL_PREFIX = 'skill:';
    /** Where a tool comes from, with the number of its connection: `custom:`, `mcp:17:`. */
    private const SOURCE_PREFIX = '~^(?:mcp:[^:]+|[a-z_]+):~';
    /** The notice is rendered from Markdown, and a title is free text of another person: `of()` never returns a link. Everything else shows `ofStored()` as plain text. */
    private const LINK_MARKUP = '~[\[\]<>]|\(?[a-z][a-z0-9+.-]*://[^\s)]*\)?~iu';
    private const MAX_CHARS = 120;

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function of(ToolDescriptor $tool, string $locale): string
    {
        $name = $this->ofBuiltIn($tool->name, $locale);
        if (null !== $name) {
            return $name;
        }
        $plain = $tool->title === $tool->name ? '' : (string) preg_replace(self::LINK_MARKUP, ' ', $tool->title);
        $plain = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $plain)), 0, self::MAX_CHARS);

        return '' === $plain ? $this->unnamed($locale) : $plain;
    }

    /**
     * The name of a stored approval's action. The row keeps the title the tool
     * had when it asked, so the name of a built-in action is looked up here,
     * for rows of any age.
     */
    public function ofStored(Approval $approval, string $locale): string
    {
        $title = self::storedTitle($approval);

        return $this->ofBuiltIn(self::action($approval), $locale)
            ?? ('' === trim($title) || $title === $approval->getTool() ? $this->unnamed($locale) : $title);
    }

    /**
     * The name of an approval whose content went with its chat, the title
     * included: what the tool itself is called, so the person still sees which
     * one ran.
     */
    public function ofEmptied(Approval $approval, string $locale): string
    {
        return $this->ofBuiltIn($approval->getTool(), $locale)
            ?? (string) preg_replace(self::SOURCE_PREFIX, '', $approval->getTool());
    }

    /** The action a person approves: the tool, or the one of Synaplan that uses it. */
    public static function action(Approval $approval): string
    {
        return ChatRunNotion::asksFor($approval->getTool(), $approval->getArgs() ?? [])
            ? SkillToolSource::nameFor(Capability::SaveToNotion)
            : $approval->getTool();
    }

    /** Whether Synaplan itself names the action and what it is given. */
    public function isBuiltIn(string $tool): bool
    {
        return null !== $this->ofBuiltIn($tool, 'en');
    }

    /** A title may hold the sign that ends it, so the first detail says where it ends. */
    private static function storedTitle(Approval $approval): string
    {
        $preview = (string) $approval->getPreview();
        $ends = [];
        foreach (array_keys($approval->getArgs() ?? []) as $name) {
            $at = mb_strpos($preview, ApprovalArgsRedactor::TITLE_END.$name.': ');
            if (false !== $at) {
                $ends[] = $at;
            }
        }
        if ([] !== $ends) {
            return mb_substr($preview, 0, min($ends));
        }

        return ApprovalArgsRedactor::parts($preview)[0];
    }

    /** Null for a tool that brings its own title. */
    private function ofBuiltIn(string $tool, string $locale): ?string
    {
        $key = self::CATALOG_KEY.$tool;
        $name = $this->translator->trans($key, [], 'emails', $locale);
        if ($key !== $name) {
            return $name;
        }

        return str_starts_with($tool, self::SKILL_PREFIX) ? $this->unnamed($locale) : null;
    }

    private function unnamed(string $locale): string
    {
        return $this->translator->trans(self::UNNAMED_KEY, [], 'emails', $locale);
    }
}
