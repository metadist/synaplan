<?php

declare(strict_types=1);

namespace App\Service\Iam;

use App\Entity\AuditLogEntry;
use App\Repository\AuditLogEntryRepository;

final readonly class AuditLogWriter
{
    public function __construct(
        private AuditLogEntryRepository $auditLogEntryRepository,
    ) {
    }

    /**
     * @param array<string, mixed>|null $subject
     */
    public function record(
        int $actorId,
        string $action,
        string $resourceKind = '',
        string $resourceId = '',
        ?array $subject = null,
        string $ip = '',
    ): void {
        $entry = new AuditLogEntry();
        $entry->setActorId($actorId);
        $entry->setAction($action);
        $entry->setResourceKind($resourceKind);
        $entry->setResourceId($resourceId);
        // An empty array is stored (and later JSON-encoded) as `[]`, not `{}`.
        // The subject is a metadata object or nothing, so normalize empty to
        // null — keeps the persisted shape consistent with the API contract.
        $entry->setSubject([] === $subject ? null : $subject);
        $entry->setIp($ip);

        $this->auditLogEntryRepository->save($entry);
    }

    /**
     * The same row, written at once in the caller's database transaction
     * instead of with the next flush. For a change that is itself one
     * statement: the two commit together, and a failure of either leaves
     * the entity manager of the request as it was.
     *
     * @param array<string, mixed>|null $subject
     */
    public function append(
        int $actorId,
        string $action,
        string $resourceKind = '',
        string $resourceId = '',
        ?array $subject = null,
        string $ip = '',
    ): void {
        $this->auditLogEntryRepository->append($actorId, $action, $resourceKind, $resourceId, [] === $subject ? null : $subject, $ip);
    }
}
