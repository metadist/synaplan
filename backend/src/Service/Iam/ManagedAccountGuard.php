<?php

declare(strict_types=1);

namespace App\Service\Iam;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Model\ManagedAccount;
use App\Model\ManagedAccountAction;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account its sign-in manages (`User::isManagedExternally()`) gets its
 * name, email, admin role and directory groups from the identity provider,
 * and its next sign-in may overwrite a change made here.
 *
 * An administrator in the browser confirms such a change first: the request
 * names the account in the header `X-Synaplan-Confirm-Managed`. Without it
 * the change is refused with 409 `MANAGED_ACCOUNT`. A request with an API key
 * is a script and keeps the answer it had before. A local account needs no
 * header. Every change that goes through to a managed account, confirmed or
 * by a script, writes the audit row `admin.managed_account_change`.
 */
final readonly class ManagedAccountGuard
{
    public const AUDIT_ACTION = 'admin.managed_account_change';
    private const PENDING = '_managed_account_change';

    public function __construct(
        private AuditLogWriter $audit,
    ) {
    }

    /**
     * Call before the change, once the target is known. The audit row is
     * written when the answer is a success, so a change that fails later
     * leaves none.
     *
     * @throws ManagedAccountNotConfirmedException
     */
    public function assertConfirmed(User $actor, User $target, Request $request, ManagedAccountAction $action): void
    {
        if (!$target->isManagedExternally()) {
            return;
        }

        $byScript = $request->attributes->get('api_key') instanceof ApiKey;
        if (!$byScript && $request->headers->get(ManagedAccount::CONFIRM_HEADER) !== (string) $target->getId()) {
            throw new ManagedAccountNotConfirmedException((int) $target->getId());
        }

        $request->attributes->set(self::PENDING, [
            'actor' => (int) $actor->getId(),
            'target' => (int) $target->getId(),
            'subject' => [
                'action' => $action->value,
                'email' => $target->getMail(),
                'via' => $byScript ? 'api_key' : 'confirmed',
            ],
        ]);
    }

    /**
     * Writes the audit row of a confirmed change once its answer is known.
     */
    public function recordAnswer(Request $request, Response $response): void
    {
        $pending = $request->attributes->get(self::PENDING);
        if (!is_array($pending) || !$response->isSuccessful()) {
            return;
        }
        $request->attributes->remove(self::PENDING);

        $this->audit->record(
            (int) $pending['actor'],
            self::AUDIT_ACTION,
            'user',
            (string) $pending['target'],
            is_array($pending['subject']) ? $pending['subject'] : null,
            (string) $request->getClientIp(),
        );
    }
}
