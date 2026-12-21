<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\EventSubscriber\PartnerPlanSaleGuard;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An account whose sign-in partner pays for it, through the whole kernel:
 * no plan is sold to it, a top-up is not refused for that reason, and the
 * app learns who manages the plan. Everyone else is untouched.
 */
final class PartnerPaidPlanRoutesTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const VARIABLES = ['OIDC_PARTNER_ISSUERS', 'OIDC_PARTNER_ACME_CLIENT_SECRET'];

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
        parent::tearDown();
    }

    public function testNoPlanIsSoldToAPartnersCustomerOnTheWebOrThroughAStore(): void
    {
        $client = $this->clientWithPartner(['payer' => 'partner', 'level' => 'EDU', 'accountUrl' => 'https://portal.acme.example/account']);
        $this->authenticateClient($client, $this->account(['oidc_partner' => 'acme']));

        foreach (['/api/v1/subscription/checkout' => ['planId' => 'PRO'], '/api/v1/iap/verify' => ['platform' => 'ios']] as $path => $body) {
            $client->request('POST', $path, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body));

            self::assertResponseStatusCodeSame(409, $path);
            self::assertSame([
                'error' => 'ACME Cloud manages the plan of this account.',
                'code' => PartnerPlanSaleGuard::CODE,
                'partner' => 'ACME Cloud',
                'accountUrl' => 'https://portal.acme.example/account',
            ], json_decode((string) $client->getResponse()->getContent(), true));
        }
    }

    public function testATopUpAndTheOtherBillingRoutesAreNotRefusedForThePartnersSake(): void
    {
        $client = $this->clientWithPartner(['payer' => 'partner', 'level' => 'EDU']);
        $this->authenticateClient($client, $this->account(['oidc_partner' => 'acme']));

        foreach (['POST' => '/api/v1/subscription/topup', 'GET' => '/api/v1/subscription/status'] as $method => $path) {
            $client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

            $answer = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertNotSame(PartnerPlanSaleGuard::CODE, is_array($answer) ? ($answer['code'] ?? null) : null, $path);
        }
    }

    public function testTheAppLearnsWhoManagesThePlan(): void
    {
        $client = $this->clientWithPartner(['payer' => 'partner', 'level' => 'EDU']);
        $this->authenticateClient($client, $this->account(['oidc_partner' => 'acme', 'partner_account_url' => 'https://portal.acme.example/u/1001']));

        $client->request('GET', '/api/v1/config/runtime');

        self::assertResponseIsSuccessful();
        $config = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(['name' => 'ACME Cloud', 'accountUrl' => 'https://portal.acme.example/u/1001', 'ownPlan' => false], $config['managedBy']);
    }

    public function testAnAccountThatPaysForItselfIsNotTouched(): void
    {
        $client = $this->clientWithPartner([]);
        $this->authenticateClient($client, $this->account(['oidc_partner' => 'acme']));

        $client->request('GET', '/api/v1/config/runtime');
        self::assertNull(json_decode((string) $client->getResponse()->getContent(), true)['managedBy']);

        $client->request('POST', '/api/v1/iap/verify', server: ['CONTENT_TYPE' => 'application/json'], content: '{"platform":"ios"}');
        $answer = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertNotSame(PartnerPlanSaleGuard::CODE, is_array($answer) ? ($answer['code'] ?? null) : null);
    }

    public function testAStorePlanTheAccountAlreadyHoldsKeepsReportingButTheWebSellsNothing(): void
    {
        $client = $this->clientWithPartner(['payer' => 'partner', 'level' => 'EDU']);
        $user = $this->account(['oidc_partner' => 'acme']);
        static::getContainer()->get(LevelGrantService::class)->replace($user, LevelGrantSource::IAP, 'PRO', 'store-test-own-plan', null);
        $this->authenticateClient($client, $user);

        $client->request('GET', '/api/v1/config/runtime');
        self::assertTrue(json_decode((string) $client->getResponse()->getContent(), true)['managedBy']['ownPlan']);

        $client->request('POST', '/api/v1/iap/verify', server: ['CONTENT_TYPE' => 'application/json'], content: '{"platform":"ios"}');
        $answer = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertNotSame(PartnerPlanSaleGuard::CODE, is_array($answer) ? ($answer['code'] ?? null) : null, 'A restore of the held store plan is no new sale.');

        $client->request('POST', '/api/v1/subscription/checkout', server: ['CONTENT_TYPE' => 'application/json'], content: '{"planId":"PRO"}');
        self::assertResponseStatusCodeSame(409);
    }

    public function testAnInstallWithoutPartnersAnswersNoManager(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->authenticateClient($client, $this->account([]));

        $client->request('GET', '/api/v1/config/runtime');
        $config = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('managedBy', $config);
        self::assertNull($config['managedBy']);

        $client->request('GET', '/api/v1/config/runtime', server: ['HTTP_COOKIE' => '']);
        self::assertResponseIsSuccessful();
    }

    /**
     * @param array<string, mixed> $plan the fields of who pays, added to the partner's entry
     */
    private function clientWithPartner(array $plan): KernelBrowser
    {
        $entry = ['slug' => 'acme', 'name' => 'ACME Cloud', 'issuer' => 'https://login.acme.example/realms/main', 'clientId' => 'synaplan'] + $plan;
        foreach (['OIDC_PARTNER_ISSUERS' => (string) json_encode([$entry]), 'OIDC_PARTNER_ACME_CLIENT_SECRET' => 'test-partner-acme-secret'] as $name => $value) {
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
        $client = static::createClient();
        $client->disableReboot();

        return $client;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function account(array $details): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setMail('paid-plan-'.bin2hex(random_bytes(4)).'@partner.example.test');
        $user->setProviderId(isset($details['oidc_partner']) ? 'keycloak' : 'local');
        $user->setCreated(date('YmdHis'));
        $user->setUserDetails($details);
        $user->setPaymentDetails([]);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
