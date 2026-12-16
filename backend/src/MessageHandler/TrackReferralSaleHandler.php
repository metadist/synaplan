<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\TrackReferralSale;
use App\Service\Referral\DubClient;
use App\Service\Referral\DubRequestFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Dub answers 404, or 200 without a sale, while the lead of this account is
 * not recorded yet; both are retryable, so the transport tries again after
 * the lead.
 */
#[AsMessageHandler]
final readonly class TrackReferralSaleHandler
{
    public function __construct(
        private DubClient $dub,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TrackReferralSale $message): void
    {
        if (!$this->dub->isConfigured()) {
            return;
        }

        try {
            $this->dub->trackSale($message->userId, $message->invoiceId, $message->amountCents, $message->currency);
        } catch (DubRequestFailed $e) {
            if ($e->isRetryable()) {
                throw $e;
            }
            $this->logger->warning('Referral sale not recorded by Dub', ['user_id' => $message->userId, 'invoice_id' => $message->invoiceId, 'error' => $e->getMessage()]);

            return;
        }
        $this->logger->info('Referral sale recorded', ['user_id' => $message->userId, 'invoice_id' => $message->invoiceId]);
    }
}
