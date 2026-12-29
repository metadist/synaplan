<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a person calls an action that asks for approval, for the mails about
 * it. `useApprovalAction` names the built-in actions the same way in the web app.
 *
 * A built-in action has its name in the mail catalog; every other tool brings
 * its own title. The tool's internal name (`skill:email_me`, `mcp:17:search`)
 * is never shown.
 */
final readonly class ApprovalActionName
{
    /** Names of the built-in actions, by the tool's internal name. */
    private const CATALOG_KEY = 'email.approval_request.action.';
    private const UNNAMED_KEY = 'email.approval_request.unnamed_tool';
    /** The title of a skill is its capability code, not a name. */
    private const SKILL_PREFIX = 'skill:';
    /** The notice is rendered from Markdown, and a title is free text of another person: `of()` never returns a link. The digest shows `summary()` as it stands. */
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
     * The stored approval in one line: the name of its action and what it does.
     * The row keeps the title the tool had when it asked, so the name of a
     * built-in action is looked up here, for rows of any age.
     */
    public function summary(Approval $approval, string $locale): string
    {
        [$title, $details] = ApprovalArgsRedactor::parts((string) $approval->getPreview());
        $name = $this->ofBuiltIn($approval->getTool(), $locale)
            ?? ('' === trim($title) || $title === $approval->getTool() ? $this->unnamed($locale) : $title);

        return trim((string) preg_replace('/\s+/u', ' ', '' === $details ? $name : $name.ApprovalArgsRedactor::TITLE_END.$details));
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
