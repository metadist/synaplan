<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AgentTemplate\AgentPublishReview;

/**
 * One approval the way the web app gets it: which action asks, what it was
 * given, where it comes from and who decided.
 */
final readonly class ApprovalRow
{
    /** What the call was given. Another person's, so an administrator does not get it. */
    public const WHAT_WAS_ASKED = ['preview', 'title', 'fields', 'resolvedRequest'];

    public function __construct(
        private ApprovalActionName $names,
        private ApprovalFields $fields,
        private ?ApprovalOrigin $origin = null,
        private ?UserRepository $users = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function of(Approval $approval, string $locale): array
    {
        $reference = $this->origin?->of($approval->getRequestedBy()) ?? ApprovalReference::parse($approval->getRequestedBy());
        $fields = $this->fields->of($approval, $locale);
        $request = $approval->getArgs()[Approval::ARGS_RESOLVED_REQUEST] ?? null;

        return [
            'id' => $approval->getId(),
            'tool' => $approval->getTool(),
            'sideEffect' => $approval->getSideEffect(),
            'preview' => $approval->getPreview(),
            'title' => $this->title($approval, null !== $fields, $locale),
            'fields' => $fields,
            'status' => $approval->getStatus(),
            'expiresAt' => $approval->getExpiresAt(),
            'created' => $approval->getCreated(),
            'decidedAt' => $approval->getDecidedAt(),
            'decidedBy' => $approval->getDecidedBy(),
            'decidedByName' => $this->deciderName($approval),
            'resolvedRequest' => ApprovalArgsRedactor::request(is_array($request) ? $request : null),
            'requestedBy' => $reference->toArray(),
            'canDecide' => AgentPublishReview::TOOL !== $approval->getTool(),
        ];
    }

    private function title(Approval $approval, bool $hasFields, string $locale): ?string
    {
        if ($hasFields) {
            return $this->names->ofStored($approval, $locale);
        }

        // Beside a preview the title alone would leave out what stands behind it.
        return null === $approval->getPreview() ? $this->names->ofEmptied($approval, $locale) : null;
    }

    private function deciderName(Approval $approval): ?string
    {
        $id = $approval->getDecidedBy();
        $user = null === $id ? null : $this->users?->find($id);

        return $user instanceof User ? $user->getDisplayName() : null;
    }
}
