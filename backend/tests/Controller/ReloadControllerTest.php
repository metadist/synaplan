<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\ReloadController;
use App\Entity\ApiKey;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Security\ApiKeyScope;
use App\Service\Auth\TokenService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET` and `PUT /api/v1/subscription/reload`: a person reads and changes
 * their own reload, and nobody else's. The routes take no id, so there is
 * no other account to reach; what is checked here is the sign-in, the
 * documented body, and every refusal with its code. The person has to be
 * signed in themselves: an API key of theirs is refused (money rule M2).
 *
 * The same holds for the two routes that charge, `POST …/reload/now` and
 * `POST …/reload/retry`: no sign-in, an API key, or the mobile app never
 * reaches the payment provider. What a reload does once it is allowed is
 * `ReloadByHandTest`.
 */
final class ReloadControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const URL = '/api/v1/subscription/reload';

    private const STRIPE = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload', 'status' => 'active'];

    private KernelBrowser $client;

    /** @var list<int> accounts whose reload rows are removed after the test */
    private array $accounts = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        foreach ($this->accounts as $id) {
            $connection->executeStatement('DELETE FROM BBILLING_RELOADS WHERE BUSERID = ?', [$id]);
        }
        static::getContainer()->get(ConfigRepository::class)->deleteValue(0, BillingSetting::GROUP, BillingSetting::RELOAD_MIN_EUR->value);
        parent::tearDown();
    }

    public function testWithoutASignInNothingIsReadOrChanged(): void
    {
        $this->client->request('GET', self::URL);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());

        $this->put(['amount_eur' => 30, 'auto' => true]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function keysWithFullAccess(): iterable
    {
        yield 'a key with every scope' => ['sk_reload_test_wildcard_0000000000000000000000000000000000000001', [ApiKeyScope::WILDCARD]];
        yield 'a key from before scopes were enforced' => ['sk_reload_test_legacy_000000000000000000000000000000000000000002', [ApiKeyScope::LEGACY]];
    }

    /** @param list<string> $scopes */
    #[DataProvider('keysWithFullAccess')]
    public function testNoApiKeyGivesOrChangesTheConsent(string $secret, array $scopes): void
    {
        $user = $this->account('reload-key@synaplan.internal', ['subscription' => self::STRIPE]);
        $this->apiKey($user, $secret, $scopes);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->statusWithKey('PUT', $secret, '{"amount_eur":500,"auto":true}'), 'a key is not the person');
        self::assertArrayNotHasKey('reload', $this->paymentDetailsOf($user), 'nothing was stored');

        self::assertSame(Response::HTTP_FORBIDDEN, $this->statusWithKey('PUT', $secret, '{"auto":false}'));
        self::assertSame(Response::HTTP_FORBIDDEN, $this->statusWithKey('GET', $secret));

        // The same person, signed in, is accepted.
        $this->authenticateClient($this->client, $user);
        $this->put(['auto' => true]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->json()['auto'] ?? null);
    }

    public function testWithoutASignInNothingIsCharged(): void
    {
        $gateway = $this->watchedGateway();

        foreach (['/now', '/retry'] as $route) {
            $this->client->request('POST', self::URL.$route, server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":50}');
            self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode(), $route);
        }

        self::assertSame([], $gateway->calls);
    }

    /** @param list<string> $scopes */
    #[DataProvider('keysWithFullAccess')]
    public function testNoApiKeyStartsOrRetriesAReload(string $secret, array $scopes): void
    {
        $gateway = $this->watchedGateway();
        $user = $this->account('reload-key-charge@synaplan.internal', ['stripe_customer_id' => 'cus_test_reload_key', 'subscription' => self::STRIPE]);
        $this->apiKey($user, $secret, $scopes);

        foreach (['/now', '/retry'] as $route) {
            $this->client->request('POST', self::URL.$route, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $secret], content: '{"amount_eur":50}');
            self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), 'a key is not the person: '.$route);
        }

        self::assertSame([], $gateway->calls, 'the payment provider was never asked');
        self::assertSame(0, $this->reloadsOf($user), 'no reload was started');

        // The same person, signed in, is charged.
        $this->authenticateClient($this->client, $user);
        $this->client->request('POST', self::URL.'/now', server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":50}');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('paid', $this->json()['state'] ?? null);
        self::assertSame(1, $this->reloadsOf($user));
    }

    /** @param list<string> $scopes */
    #[DataProvider('keysWithFullAccess')]
    public function testNoApiKeyReadsOrEndsAReload(string $secret, array $scopes): void
    {
        $gateway = $this->watchedGateway();
        $user = $this->account('reload-key-records@synaplan.internal', ['stripe_customer_id' => 'cus_test_reload_key_records', 'subscription' => self::STRIPE]);
        $this->apiKey($user, $secret, $scopes);

        foreach ([['GET', '/history'], ['GET', '/card'], ['POST', '/invoice'], ['POST', '/cancel']] as [$method, $route]) {
            $this->client->request($method, self::URL.$route, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $secret], content: 'POST' === $method ? '{"reload_id":1}' : null);
            self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), 'a key is not the person: '.$route);
        }

        self::assertSame([], $gateway->calls, 'the payment provider was never asked');
    }

    public function testInsideTheMobileAppAReloadIsRefused(): void
    {
        $gateway = $this->watchedGateway();
        $user = $this->signIn('reload-app@synaplan.internal', ['stripe_customer_id' => 'cus_test_reload_app', 'subscription' => self::STRIPE]);

        foreach (['/now', '/retry'] as $route) {
            $this->client->request('POST', self::URL.$route, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'Synaplan Mobile V2.4'], content: '{"amount_eur":50}');
            self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $route);
            self::assertSame('NATIVE_CHANNEL_REQUIRES_IAP', $this->json()['code'] ?? null);
        }

        self::assertSame([], $gateway->calls, 'purchases in the app go through the store');
        self::assertSame(0, $this->reloadsOf($user));
    }

    public function testAPersonWhoChoseNothingSeesTheDefaultsOfTheirPlan(): void
    {
        $this->signIn('reload-get@synaplan.internal', []);

        $this->client->request('GET', self::URL);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            [
                'amount_eur' => 50,
                'auto' => false,
                'consent_at' => null,
                'consent_source' => null,
                'state' => 'none',
                'reload_id' => null,
                'reload_amount_eur' => null,
                'last_error_code' => null,
                'hosted_invoice_url' => null,
                'payment_method' => null,
                'reloads_this_period' => 0,
                'cap' => 5,
                'trigger_eur' => 1,
                'auto_available' => false,
                'payer' => 'none',
                'replaces_topup' => true,
                'seat_budget' => true,
                'plan_renews' => true,
                'limits' => ['min_eur' => 10, 'max_eur' => 200, 'trigger_eur' => 1, 'max_per_period' => 5],
            ],
            $this->json(),
        );
    }

    public function testAChosenAmountIsStoredForThatPersonOnly(): void
    {
        $other = $this->account('reload-other@synaplan.internal', []);
        $this->signIn('reload-put@synaplan.internal', []);

        $this->put(['amount_eur' => 30]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $saved = $this->json();
        $this->client->request('GET', self::URL);
        $readBack = $this->json();

        self::assertSame(30, $saved['amount_eur'] ?? null);
        self::assertSame(30, $readBack['amount_eur'] ?? null, 'the next request reads it back');
        self::assertArrayNotHasKey('reload', $this->paymentDetailsOf($other));
    }

    public function testEveryRefusedAmountHasItsCode(): void
    {
        $this->signIn('reload-amounts@synaplan.internal', []);

        foreach ([[9, 'RELOAD_AMOUNT_TOO_LOW'], [10.5, 'RELOAD_AMOUNT_INVALID'], [201, 'RELOAD_AMOUNT_INVALID'], ['30', 'RELOAD_AMOUNT_INVALID']] as [$amount, $code]) {
            $this->put(['amount_eur' => $amount]);

            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), json_encode($amount).' is refused');
            self::assertSame($code, $this->json()['code'] ?? null);
            self::assertNotSame('', $this->json()['error'] ?? '');
        }

        foreach ([10, 200] as $amount) {
            $this->put(['amount_eur' => $amount]);
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
            self::assertSame($amount, $this->json()['amount_eur'] ?? null);
        }
    }

    public function testABodyThatIsNoSettingsObjectIsABadRequest(): void
    {
        $this->signIn('reload-body@synaplan.internal', []);

        foreach (['{broken', '"text"', '[30]', '{"auto":"yes"}', '{"auto":1}'] as $body) {
            $this->client->request('PUT', self::URL, server: ['CONTENT_TYPE' => 'application/json'], content: $body);

            self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), $body);
        }
    }

    public function testAFieldSentAsNullIsRefusedAndNothingIsStored(): void
    {
        $user = $this->signIn('reload-null@synaplan.internal', []);

        // null is no boolean: it is not the same as leaving auto out.
        $this->client->request('PUT', self::URL, server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":30,"auto":null}');
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertArrayNotHasKey('reload', $this->paymentDetailsOf($user), 'the amount of the same request is not stored');

        $this->client->request('PUT', self::URL, server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":null,"auto":false}');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_AMOUNT_INVALID', $this->json()['code'] ?? null);
        self::assertArrayNotHasKey('reload', $this->paymentDetailsOf($user), 'the switch of the same request is not stored');

        foreach (['trigger_eur' => 'RELOAD_TRIGGER_INVALID', 'max_per_period' => 'RELOAD_MAX_PER_PERIOD_INVALID'] as $field => $code) {
            $this->client->request('PUT', self::URL, server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":30,"'.$field.'":null}');
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), $field);
            self::assertSame($code, $this->json()['code'] ?? null);
            self::assertArrayNotHasKey('reload', $this->paymentDetailsOf($user), 'the amount of the same request is not stored');
        }
    }

    public function testAPersonStoresWhenAndHowOftenTheirBudgetReloads(): void
    {
        $user = $this->signIn('reload-numbers@synaplan.internal', []);

        $this->put(['amount_eur' => 20, 'trigger_eur' => 5, 'max_per_period' => 2]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame([20, 5, 2], [$this->json()['amount_eur'] ?? null, $this->json()['trigger_eur'] ?? null, $this->json()['cap'] ?? null]);
        self::assertSame(5, $this->json()['limits']['max_per_period'] ?? null, 'the most a person can choose stays the operator\'s');
        self::assertSame(['amount_eur' => 20, 'max_per_period' => 2, 'trigger_eur' => 5], $this->paymentDetailsOf($user)['reload'] ?? null);

        foreach ([[['max_per_period' => 6], 'RELOAD_MAX_PER_PERIOD_INVALID'], [['max_per_period' => 0], 'RELOAD_MAX_PER_PERIOD_INVALID'], [['trigger_eur' => 20], 'RELOAD_TRIGGER_INVALID'], [['amount_eur' => 5, 'trigger_eur' => 1], 'RELOAD_AMOUNT_TOO_LOW']] as [$body, $code]) {
            $this->put($body);

            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), json_encode($body).' is refused');
            self::assertSame($code, $this->json()['code'] ?? null);
        }
        self::assertSame(['amount_eur' => 20, 'max_per_period' => 2, 'trigger_eur' => 5], $this->paymentDetailsOf($user)['reload'] ?? null, 'a refused change stores nothing');
    }

    public function testAnAccountWithNoPayerStoresAnAmountAndCannotSwitchAutoOn(): void
    {
        $this->signIn('reload-nopayer@synaplan.internal', []);

        $this->put(['amount_eur' => 20, 'auto' => true]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_NEEDS_SAVED_CARD', $this->json()['code'] ?? null);

        $this->put(['amount_eur' => 20]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(20, $this->json()['amount_eur'] ?? null);
        self::assertFalse($this->json()['auto'] ?? null);
    }

    public function testAStripeSubscriberSwitchesAutoOnWithConsentAndOffAgain(): void
    {
        $this->signIn('reload-auto@synaplan.internal', ['subscription' => self::STRIPE]);

        $this->put(['auto' => true]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $on = $this->json();
        self::assertTrue($on['auto'] ?? null);
        self::assertSame('plan_page', $on['consent_source'] ?? null);
        self::assertEqualsWithDelta(time(), $on['consent_at'] ?? 0, 60);
        self::assertSame('stripe', $on['payer'] ?? null);

        $this->put(['auto' => false]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $off = $this->json();
        self::assertFalse($off['auto'] ?? null);
        self::assertNull($off['consent_at']);
        self::assertNull($off['consent_source']);
    }

    /**
     * Only the person agrees to charges. An administrator acting as them may
     * withdraw the consent, and may neither give it nor change the amount.
     */
    public function testAnAdministratorActingAsThePersonCanOnlySwitchAutoOff(): void
    {
        $user = $this->signIn('reload-acted-for@synaplan.internal', ['subscription' => self::STRIPE]);
        $this->put(['amount_eur' => 20, 'auto' => true]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $administrator = $this->account('reload-acting-admin@synaplan.internal', []);
        $administrator->setUserLevel('ADMIN');
        static::getContainer()->get('doctrine')->getManager()->flush();
        $this->client->getCookieJar()->set(new Cookie(
            TokenService::ACCESS_COOKIE,
            static::getContainer()->get(TokenService::class)->generateAccessToken($user, (int) $administrator->getId()),
            (string) (time() + TokenService::ACCESS_TOKEN_TTL),
            '/',
            'localhost',
        ));

        foreach ([['amount_eur' => 50], ['amount_eur' => 50, 'auto' => false], ['max_per_period' => 1], ['trigger_eur' => 5, 'auto' => false]] as $body) {
            $this->put($body);
            self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
            self::assertSame(ReloadController::IMPERSONATION, $this->json()['code'] ?? null);
        }
        self::assertSame(20, $this->paymentDetailsOf($user)['reload']['amount_eur'] ?? null, 'the amount stays as the person chose it');
        self::assertTrue($this->paymentDetailsOf($user)['reload']['auto'] ?? null);

        $this->put(['auto' => false]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->json()['auto'] ?? null);

        $this->put(['auto' => true]);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ReloadController::IMPERSONATION, $this->json()['code'] ?? null);
        $stored = $this->paymentDetailsOf($user)['reload'] ?? [];
        self::assertFalse($stored['auto'] ?? null, 'the consent is not given back');
        self::assertArrayNotHasKey('consent_at', $stored);
    }

    public function testAnAppStoreSubscriberHasNoReloadSettings(): void
    {
        $this->signIn('reload-store@synaplan.internal', ['subscription' => ['source' => 'apple', 'status' => 'active']]);

        $this->put(['amount_eur' => 30]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('PAYER_NOT_STRIPE', $this->json()['code'] ?? null);

        $this->client->request('GET', self::URL);
        self::assertSame('other', $this->json()['payer'] ?? null);
        self::assertFalse($this->json()['auto'] ?? null);
    }

    public function testAnOpenReloadIsShownWithItsStateAndItsError(): void
    {
        $user = $this->signIn('reload-open@synaplan.internal', ['subscription' => self::STRIPE]);
        static::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO BBILLING_RELOADS (BUSERID, BAMOUNT, BSTATUS, BTRIGGER, BOPEN, BHOSTED_URL, BERROR_CODE, BCREATED, BUPDATED)
             VALUES (?, '10.00', 'failed', 'auto', 1, 'https://invoice.example.test/i/in_test_open', 'card_declined', ?, ?)",
            [(int) $user->getId(), time(), time()],
        );

        $this->client->request('GET', self::URL);

        $body = $this->json();
        self::assertSame('failed', $body['state'] ?? null);
        self::assertSame('card_declined', $body['last_error_code'] ?? null);
        self::assertSame('https://invoice.example.test/i/in_test_open', $body['hosted_invoice_url'] ?? null);
        self::assertSame(1, $body['reloads_this_period'] ?? null);
    }

    public function testAStoredLimitOfTheInstallDecidesWhatIsAccepted(): void
    {
        $this->signIn('reload-limits@synaplan.internal', []);
        static::getContainer()->get(ConfigRepository::class)->setValue(0, BillingSetting::GROUP, BillingSetting::RELOAD_MIN_EUR->value, '5');

        $this->put(['amount_eur' => 5]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(5, $this->json()['amount_eur'] ?? null);
        self::assertSame(5, $this->json()['limits']['min_eur'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function put(array $body): void
    {
        $this->client->request(
            'PUT',
            self::URL,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $body, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * A PRO account with these payment details, signed in on the client.
     *
     * @param array<string, mixed> $paymentDetails
     */
    private function signIn(string $email, array $paymentDetails): User
    {
        $user = $this->account($email, $paymentDetails);
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /**
     * @param array<string, mixed> $paymentDetails
     */
    private function account(string $email, array $paymentDetails): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if (!$user instanceof User) {
            $user = (new User())
                ->setMail($email)
                ->setType('WEB')
                ->setProviderId('reload-'.uniqid())
                ->setUserLevel('PRO');
            $user->setCreated(date('YmdHis'));
            $user->setEmailVerified(true);
            $em->persist($user);
        }
        $user->setPaymentDetails($paymentDetails);
        $em->flush();
        $this->accounts[] = (int) $user->getId();

        return $user;
    }

    /**
     * An active API key of $user with these scopes.
     *
     * @param list<string> $scopes
     */
    private function apiKey(User $user, string $secret, array $scopes): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $key = $em->getRepository(ApiKey::class)->findOneBy(['key' => $secret]);
        if (!$key instanceof ApiKey) {
            $key = new ApiKey();
            $key->setKey($secret);
            $key->setName('Reload test');
            $em->persist($key);
        }
        $key->setOwner($user);
        $key->setStatus('active');
        $key->setScopes($scopes);
        $em->flush();
    }

    /**
     * Puts a fake payment provider under the reload for every request of
     * this test, and returns it so the test can read the calls it got.
     */
    private function watchedGateway(): FakeReloadChargeGateway
    {
        $this->client->disableReboot();
        $gateway = new FakeReloadChargeGateway();
        static::getContainer()->set(ReloadChargeGateway::class, $gateway);

        return $gateway;
    }

    /** How many reloads $user has, in any state. */
    private function reloadsOf(User $user): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM BBILLING_RELOADS WHERE BUSERID = ?', [(int) $user->getId()]);
    }

    /** Calls the reload route with an API key and returns the status of the answer. */
    private function statusWithKey(string $method, string $secret, ?string $body = null): int
    {
        $this->client->request($method, self::URL, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $secret], content: $body);

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentDetailsOf(User $user): array
    {
        $stored = static::getContainer()->get(Connection::class)->fetchOne('SELECT BPAYMENTDETAILS FROM BUSER WHERE BID = ?', [(int) $user->getId()]);
        $decoded = json_decode((string) $stored, true);

        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }
}
