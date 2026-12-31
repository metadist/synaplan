<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Entity\InboundEmailHandler;
use App\Repository\InboundEmailHandlerRepository;
use App\Repository\WidgetRepository;

/**
 * What a person calls the mailbox or widget an agent reacts to. The draft
 * holds `owner id:id`, which says nothing to anybody.
 */
final readonly class AgentEventNames
{
    public function __construct(
        private InboundEmailHandlerRepository $mailboxes,
        private WidgetRepository $widgets,
    ) {
    }

    /**
     * The name, or the reference when nothing of the agent's owner is behind it.
     *
     * @param array<string, mixed> $event
     */
    public function of(Agent $agent, array $event): string
    {
        $kind = (string) ($event['kind'] ?? '');
        $reference = (string) ($event['mail' === $kind ? 'mailbox' : $kind] ?? '');
        $id = str_contains($reference, ':') ? substr($reference, strpos($reference, ':') + 1) : $reference;
        $ownerId = $agent->getOwnerId();
        $name = match ($kind) {
            'mail' => ctype_digit($id) ? $this->mailbox((int) $id, $ownerId) : null,
            'widget' => $this->widgets->findNamesByWidgetIds($ownerId, [$id])[$id] ?? null,
            default => null,
        };

        return null !== $name && '' !== trim($name) ? $name : $reference;
    }

    private function mailbox(int $id, int $ownerId): ?string
    {
        $mailbox = $this->mailboxes->findByIdAndUser($id, $ownerId);

        return $mailbox instanceof InboundEmailHandler ? $mailbox->getName() : null;
    }
}
