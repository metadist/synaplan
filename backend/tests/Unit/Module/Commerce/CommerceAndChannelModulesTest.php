<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Commerce;

use App\Module\Channel\WhatsappModule;
use App\Module\Commerce\MobileIapModule;
use App\Module\Commerce\StripeBillingModule;
use App\Repository\UserLevelGrantRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\StripePriceMap;
use App\Service\Iap\AppleReceiptVerifierInterface;
use App\Service\Iap\GooglePlayVerifierInterface;
use App\Service\Iap\IapPricingService;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\TestCase;

final class CommerceAndChannelModulesTest extends TestCase
{
    use BillingSettingsDoubles;

    public function testStripeAbsentNamesMissingKeysButNeverValues(): void
    {
        $module = $this->stripe(secret: '', pricePro: '', webhook: '');

        $this->assertFalse($module->isConfigured());
        $status = $module->status();
        $this->assertSame('absent', $status->state());
        $this->assertSame(['STRIPE_SECRET_KEY', 'STRIPE_PRICE_<LEVEL>', 'STRIPE_WEBHOOK_SECRET'], $status->details['missing']);
        $this->assertSame('Missing: STRIPE_SECRET_KEY, STRIPE_PRICE_<LEVEL>, STRIPE_WEBHOOK_SECRET', $status->message);
    }

    public function testStripePlaceholdersAreNotConfigured(): void
    {
        $module = $this->stripe(secret: 'sk_test_your_key_here', pricePro: 'price_1Real', webhook: 'whsec_x');

        $this->assertFalse($module->isConfigured(), 'mirrors BillingService::isEnabled()');
        $this->assertSame('Stripe keys are placeholders', $module->status()->message);
    }

    public function testAPlaceholderInAPriceSlotIsAMissingPrice(): void
    {
        $module = $this->stripe(secret: 'sk_live_abc', pricePro: 'price_xxx', webhook: 'whsec_real');

        $this->assertFalse($module->isConfigured());
        $this->assertSame(['STRIPE_PRICE_<LEVEL>'], $module->status()->details['missing']);
        $this->assertSame('Missing: STRIPE_PRICE_<LEVEL>', $module->status()->message);
    }

    public function testStripeConfiguredButWebhookMissingIsNeedsSetup(): void
    {
        $module = $this->stripe(secret: 'sk_live_abc', pricePro: 'price_1Real', webhook: '');

        $this->assertTrue($module->isConfigured());
        $status = $module->status();
        $this->assertSame('needs_setup', $status->state());
        $this->assertSame(['STRIPE_WEBHOOK_SECRET'], $status->details['missing']);
        $this->assertStringNotContainsString('sk_live_abc', json_encode($status->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testStripeFullyConfiguredIsAvailable(): void
    {
        $module = $this->stripe(secret: 'sk_live_abc', pricePro: 'price_1Real', webhook: 'whsec_real');

        $this->assertSame('available', $module->status()->state());
        $this->assertSame([], $module->status()->details['missing']);
    }

    /**
     * An install that updated and left its variables as they were: the
     * price of the Pro plan of before is still in the PRO slot, the LPRO
     * slot is empty, and accounts still pay for Legacy Pro. Every key is
     * set, so without this check the module would call itself available.
     */
    public function testStripeNamesTheLegacySlotWhileItIsEmptyAndLegacyProIsPaidFor(): void
    {
        $module = $this->stripe(secret: 'sk_live_abc', pricePro: 'price_1OldPro', webhook: 'whsec_real', legacyProIsPaidFor: true);

        $this->assertTrue($module->isConfigured(), 'Limits and budgets keep applying');
        $status = $module->status();
        $this->assertFalse($status->healthy);
        $this->assertSame('needs_setup', $status->state());
        $this->assertSame(['STRIPE_PRICE_LPRO'], $status->details['missing']);
        $this->assertSame(
            'Stripe configured but missing: STRIPE_PRICE_LPRO. Accounts still pay for the Pro plan of before the seats; its price belongs in STRIPE_PRICE_LPRO. PRO is not sold until it is set.',
            $status->message,
        );
        $this->assertStringNotContainsString('price_1OldPro', json_encode($status->toArray(), JSON_THROW_ON_ERROR));

        $withoutWebhook = $this->stripe(secret: 'sk_live_abc', pricePro: 'price_1OldPro', webhook: '', legacyProIsPaidFor: true)->status();
        $this->assertSame(['STRIPE_WEBHOOK_SECRET', 'STRIPE_PRICE_LPRO'], $withoutWebhook->details['missing']);
        $this->assertStringStartsWith('Stripe configured but missing: STRIPE_WEBHOOK_SECRET, STRIPE_PRICE_LPRO.', $withoutWebhook->message);
    }

    public function testStripeIsAvailableOnceTheLegacySlotIsFilled(): void
    {
        $module = $this->stripe(secret: 'sk_live_abc', pricePro: 'price_1NewPro', webhook: 'whsec_real', legacyProIsPaidFor: true, priceLegacyPro: 'price_1OldPro');

        $this->assertSame('available', $module->status()->state());
    }

    public function testAnEmptyLegacySlotIsNoFaultWhenNobodyPaysForLegacyPro(): void
    {
        $module = $this->stripe(secret: 'sk_live_abc', pricePro: 'price_1Real', webhook: 'whsec_real', legacyProIsPaidFor: false);

        $this->assertSame('available', $module->status()->state());
        $this->assertSame([], $module->status()->details['missing']);
    }

    public function testStripeNeverGatesSharedOrWebhookRoutes(): void
    {
        $routes = $this->stripe('', '', '')->routeNames();

        foreach (['subscription_plans', 'subscription_status', 'subscription_budget', 'stripe_webhook'] as $never) {
            $this->assertNotContains($never, $routes);
        }
        $this->assertContains('subscription_checkout', $routes);
    }

    public function testMobileIapIsConfiguredByAMappedProduct(): void
    {
        $absent = new MobileIapModule(new IapPricingService(), $this->apple(true), $this->google(true));
        $this->assertFalse($absent->isConfigured());
        $this->assertSame('absent', $absent->status()->state());

        $verified = new MobileIapModule(new IapPricingService(iapProductPro: 'com.synaplan.pro'), $this->apple(true), $this->google(false));
        $this->assertTrue($verified->isConfigured());
        $status = $verified->status();
        $this->assertSame('available', $status->state());
        $this->assertSame(['LPRO'], $status->details['products'], 'the store product of the old Pro grants Legacy Pro');
        $this->assertTrue($status->details['apple_verifier']);
        $this->assertFalse($status->details['google_verifier']);

        $unverified = new MobileIapModule(new IapPricingService(iapProductTeam: 'com.synaplan.team'), $this->apple(false), $this->google(false));
        $this->assertTrue($unverified->isConfigured());
        $this->assertSame('needs_setup', $unverified->status()->state());
    }

    public function testMobileIapNeverGatesStoreNotificationWebhooks(): void
    {
        $routes = (new MobileIapModule(new IapPricingService(), $this->apple(false), $this->google(false)))->routeNames();

        $this->assertSame(['iap_verify'], $routes);
    }

    public function testStripeReportsAnAppOnlyListThatNamesNoPlan(): void
    {
        $misspelled = $this->stripe('sk_test_valid_key', 'price_test_pro', 'whsec_test', appOnly: 'TEEM')->status();

        $this->assertTrue($misspelled->configured);
        $this->assertFalse($misspelled->healthy);
        $this->assertStringStartsWith('CONFIG_BILLING_APP_ONLY_PLANS names a plan that does not exist.', $misspelled->message);
        $this->assertTrue($this->stripe('sk_test_valid_key', 'price_test_pro', 'whsec_test', appOnly: 'TEAM,BUSINESS')->status()->healthy);
    }

    public function testWhatsappNeedsTheAccessTokenAndTheAppSecret(): void
    {
        $this->assertFalse((new WhatsappModule(false, 'token', 'verify', 'secret'))->isConfigured());
        $this->assertFalse((new WhatsappModule(true, '', 'verify', 'secret'))->isConfigured());
        $this->assertFalse((new WhatsappModule(true, 'token', 'verify', ''))->isConfigured(), 'without the app secret no inbound message can be verified');
        $this->assertTrue((new WhatsappModule(true, 'token', '', 'secret'))->isConfigured(), 'the verify token is only needed for the handshake');
        $this->assertTrue((new WhatsappModule(true, 'token', 'verify', 'secret'))->isConfigured());
    }

    public function testWhatsappStatusNamesMissingKeys(): void
    {
        $absent = (new WhatsappModule(false, '', '', ''))->status();
        $this->assertSame('absent', $absent->state());
        $this->assertSame(['WHATSAPP_ENABLED', 'WHATSAPP_ACCESS_TOKEN', 'WHATSAPP_APP_SECRET', 'WHATSAPP_WEBHOOK_VERIFY_TOKEN'], $absent->details['missing']);

        $noSecret = (new WhatsappModule(true, 'EAAB-secret-token', 'verify', ''))->status();
        $this->assertFalse($noSecret->configured);
        $this->assertSame(['WHATSAPP_APP_SECRET'], $noSecret->details['missing']);

        $noVerify = (new WhatsappModule(true, 'EAAB-secret-token', '', 'meta-app-secret'))->status();
        $this->assertSame('needs_setup', $noVerify->state());
        $this->assertSame(['WHATSAPP_WEBHOOK_VERIFY_TOKEN'], $noVerify->details['missing']);
        $encoded = json_encode($noVerify->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('EAAB-secret-token', $encoded);
        $this->assertStringNotContainsString('meta-app-secret', $encoded);

        $this->assertSame('available', (new WhatsappModule(true, 'token', 'verify', 'secret'))->status()->state());
    }

    public function testWhatsappNeverGatesTheMetaHandshakeOrTheStatusRoute(): void
    {
        $routes = (new WhatsappModule(true, 'token', 'verify', 'secret'))->routeNames();

        $this->assertNotContains('api_webhooks_whatsapp_verify', $routes);
        $this->assertNotContains('api_phone_verify_status', $routes);
        $this->assertContains('api_webhooks_whatsapp', $routes);
        $this->assertContains('api_whatsapp_assistant_*', $routes);
    }

    /**
     * @param bool $legacyProIsPaidFor whether an account holds a Stripe grant of Legacy Pro
     */
    private function stripe(string $secret, string $pricePro, string $webhook, bool $legacyProIsPaidFor = false, string $priceLegacyPro = '', string $appOnly = ''): StripeBillingModule
    {
        $prices = new StripePriceMap(['PRO' => $pricePro, 'LPRO' => $priceLegacyPro]);
        $grants = $this->createStub(UserLevelGrantRepository::class);
        $grants->method('anyHolds')->willReturn($legacyProIsPaidFor);

        return new StripeBillingModule(new BillingService($secret, $prices), $prices, new LegacyPriceSlot($prices, $grants), $this->appOnlyPlans($appOnly), $secret, $webhook);
    }

    private function apple(bool $configured): AppleReceiptVerifierInterface
    {
        $verifier = $this->createStub(AppleReceiptVerifierInterface::class);
        $verifier->method('isConfigured')->willReturn($configured);

        return $verifier;
    }

    private function google(bool $configured): GooglePlayVerifierInterface
    {
        $verifier = $this->createStub(GooglePlayVerifierInterface::class);
        $verifier->method('isConfigured')->willReturn($configured);

        return $verifier;
    }
}
