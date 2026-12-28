<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Entity\Message;
use App\Service\Email\ConnectedMailboxSearch;
use App\Service\Email\MailSearchSince;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;

/**
 * `email_search` runner — "search for infos in my emails" as a DAG data node
 * (release-4.0 plan 09 §3.3, locked shape (a): stateless LIVE search at
 * question time; nothing is indexed or persisted).
 *
 * Two mail sources behind one capability (Phase M step M3c):
 *   - IMAP: the user's active {@see InboundEmailHandler} accounts (encrypted
 *     creds) via the read-only {@see MailboxSearcher}.
 *   - Microsoft 365: the user's m365 {@see Connection}s via the read-only
 *     {@see GraphMailboxSearcher} (delegated Mail.Read).
 * Every source is searched, hits merged newest-first and capped; a failing
 * source degrades only itself.
 *
 * A DYNAMIC skill block: the planner only learns this capability exists when
 * the flag is on AND the user actually has a connected mail source — a user
 * without one never sees it, so the planner cannot plan around a missing
 * account (plan 09 §3.3 availability note).
 */
final readonly class EmailSearchRunner implements TaskRunner
{
    /** Shown when the run has nothing to read. The chat step must not invent mail. */
    private const NO_MAILBOX = [
        'en' => 'No mailbox is connected, so no mail was read.',
        'de' => 'Es ist kein Postfach verbunden, deshalb wurde keine Mail gelesen.',
        'es' => 'No hay ningún buzón conectado, así que no se leyó ningún correo.',
        'fr' => 'Aucune boîte mail n’est connectée, donc aucun message n’a été lu.',
        'tr' => 'Bağlı bir posta kutusu yok, bu yüzden hiçbir e-posta okunmadı.',
    ];

    public function __construct(
        private ConnectedMailboxSearch $mailboxes,
        private MultitaskRoutingConfig $routingConfig,
        private MailSearchSince $since,
    ) {
    }

    public function supportedCapabilities(): array
    {
        return [Capability::EmailSearch];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(
                Capability::EmailSearch,
                'Search the user\'s OWN connected email mailbox(es) live (read-only) and return the newest matching mails. Use ONLY when the user explicitly asks about their own emails ("in my emails", "what did X mail me about …"). params: query (keywords), optional from (sender), optional since (first day to search). For a period the user names relative to now ("yesterday", "last week", "this month", "the last 3 days") give since as one of '.MailSearchSince::PERIODS.' (e.g. last_3_days), never a computed date: a scheduled rerun works the period out again on its own day. Only a day the user names outright goes as YYYY-MM-DD.',
                dynamicNote: fn (?int $userId, array $context): ?string => $this->renderAvailabilityNote($userId),
                enabledFlag: MultitaskRoutingConfig::KEY_EMAIL_SEARCH_ENABLED,
                enabledDefault: false,
                requiresDynamicNote: true,
            ),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        $userId = $context->userId ?? Message::personOf($context->message);

        if (!$this->routingConfig->isFeatureEnabled(MultitaskRoutingConfig::KEY_EMAIL_SEARCH_ENABLED, $userId, false)) {
            return NodeResult::failed('email_search is disabled');
        }

        if ([] === $this->mailboxes->names((int) $userId)) {
            return NodeResult::ok($this->noMailboxSentence($context), [], [
                'email_search' => true,
                'results_count' => 0,
                'no_mailbox' => true,
            ]);
        }

        $inputs = $context->resolveInputs($node);
        $query = $this->stringValue($node->params['query'] ?? null)
            ?? $this->stringValue($inputs['query'] ?? $inputs['text'] ?? null)
            ?? (string) $context->message->getText();
        if ('' === trim($query)) {
            return NodeResult::failed('no search query for email_search');
        }

        $country = $context->options['client_country'] ?? null;
        $found = $this->mailboxes->search(
            (int) $userId,
            $query,
            $this->stringValue($node->params['from'] ?? null),
            $this->since->resolve(
                $this->stringValue($node->params['since'] ?? null),
                (int) $userId,
                is_string($country) ? $country : null,
            ),
        );
        if ([] === $found['hits']) {
            if ([] !== $found['errors'] && count($found['errors']) === $found['sources']) {
                return NodeResult::failed('could not search the mailbox: '.mb_substr(implode('; ', $found['errors']), 0, 300));
            }

            return NodeResult::ok(
                sprintf('No emails matching "%s" were found in the connected mailbox(es).', $query),
                [],
                ['email_search' => true, 'query' => $query, 'results_count' => 0],
            );
        }

        return NodeResult::ok(ConnectedMailboxSearch::format($query, $found['hits']), [], [
            'email_search' => true,
            'query' => $query,
            'results_count' => count($found['hits']),
        ]);
    }

    private function noMailboxSentence(NodeContext $context): string
    {
        $language = strtolower(substr($context->message->getLanguage(), 0, 2));

        return self::NO_MAILBOX[$language] ?? self::NO_MAILBOX['en'];
    }

    /**
     * Availability note for the planner catalog — null (block invisible)
     * when the user has no active mail source (IMAP mailbox or M365 account).
     */
    private function renderAvailabilityNote(?int $userId): ?string
    {
        if (null === $userId || $userId <= 0) {
            return null;
        }

        try {
            $names = $this->mailboxes->names($userId);
        } catch (\Throwable) {
            return null;
        }
        if ([] === $names) {
            return null;
        }

        return sprintf('  Connected mailbox(es) for this user: %s.', implode(', ', array_map(self::quoted(...), array_slice($names, 0, 5))));
    }

    /** `Work` as `"Work"`, `Work (Microsoft 365)` as `"Work" (Microsoft 365)`. */
    private static function quoted(string $name): string
    {
        $suffix = ' (Microsoft 365)';

        return str_ends_with($name, $suffix) ? '"'.substr($name, 0, -strlen($suffix)).'"'.$suffix : '"'.$name.'"';
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && '' !== trim($value) ? trim($value) : null;
    }
}
