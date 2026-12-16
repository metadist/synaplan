<?php

declare(strict_types=1);

namespace App\Module\Commerce;

use App\Message\TrackReferralLead;
use App\Message\TrackReferralSale;
use App\MessageHandler\TrackReferralLeadHandler;
use App\MessageHandler\TrackReferralSaleHandler;
use App\Module\Contract\ConfiguredBy;
use App\Module\Contract\FeatureModuleInterface;
use App\Module\Contract\MobileClass;
use App\Module\Contract\ModuleStatus;
use App\Service\Referral\DubClient;
use App\Service\Referral\DubRequestFailed;
use App\Service\Referral\ReferralClickId;
use App\Service\Referral\ReferralTracker;

/**
 * Partner referral attribution through Dub: a sign-up that arrived through
 * a partner link is reported as a lead, and each paid subscription invoice
 * of that account as a sale.
 *
 * Configured while `DUB_API_KEY` holds a workspace key. Without it nothing
 * reads the click id, nothing is stored on the account and nothing leaves
 * the installation. No route belongs to it, so the module gate changes
 * nothing. `status()` does not call Dub: the queue logs every refused event.
 */
final class ReferralAttributionModule implements FeatureModuleInterface
{
    public const ID = 'referral_attribution';

    public function __construct(
        private readonly DubClient $dub,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function labelKey(): string
    {
        return 'modules.referral_attribution.label';
    }

    public function configuredBy(): ConfiguredBy
    {
        return ConfiguredBy::env('DUB_API_KEY');
    }

    public function isConfigured(): bool
    {
        return $this->dub->isConfigured();
    }

    public function status(): ModuleStatus
    {
        if (!$this->isConfigured()) {
            return ModuleStatus::absent('DUB_API_KEY is not set');
        }

        return new ModuleStatus(configured: true, healthy: true, message: 'Referral sign-ups and paid invoices are reported to Dub');
    }

    public function capabilityIds(): array
    {
        return [];
    }

    public function routeNames(): array
    {
        return [];
    }

    public function serviceIds(): array
    {
        return [
            DubClient::class,
            DubRequestFailed::class,
            ReferralClickId::class,
            ReferralTracker::class,
            TrackReferralLead::class,
            TrackReferralSale::class,
            TrackReferralLeadHandler::class,
            TrackReferralSaleHandler::class,
        ];
    }

    public function docsAnchor(): string
    {
        return 'modules/referral-attribution';
    }

    public function mobileClass(): MobileClass
    {
        return MobileClass::BackendOnly;
    }
}
