<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Report to Dub that an account signed up through a partner referral link.
 * Queued after the account is stored, so a sign-up never waits on Dub.
 *
 * Queued in: async_index
 * Handled by: TrackReferralLeadHandler
 */
final readonly class TrackReferralLead
{
    public function __construct(
        public int $userId,
        public string $clickId,
    ) {
    }
}
