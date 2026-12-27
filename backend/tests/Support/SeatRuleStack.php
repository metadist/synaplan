<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\ApiKey;
use App\Entity\Message;
use App\Entity\Model;
use App\Entity\User;
use App\Entity\Widget;
use App\Service\Billing\BillingSetting;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Message\Chat\ChatTurn;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * The seat rule switched on in the real kernel and the real settings
 * table, for a test of the paths that pick a model.
 *
 * The rule is stored as on for the length of a test and set back
 * afterwards. The models are three chat rows and an embedding row this
 * trait writes, and whatever row a test adds; the catalog of the test
 * database is not asked. Every row belongs to the test provider, which
 * answers inside the process, so no request leaves it. The test provider
 * is the one frontier service, and the chat rows `edu` and `core` are
 * assigned to EDU and CORE; `pro` is not assigned, so it is for PRO only.
 * {@see assign()} gives a row a plan. The rows are priced cheapest first
 * (`edu`, `core`, `pro`), for the paths that look for the cheapest model.
 * EDU starts its chat on `edu`; no level has another starting model.
 * Accounts, widgets and rows are deleted again.
 *
 * A test class calls {@see switchTheSeatRuleOn()} in `setUp()` and
 * {@see putEverythingBack()} in `tearDown()`.
 */
trait SeatRuleStack
{
    /** @var list<BillingSetting> the settings a test may store; each is set back afterwards */
    private const SEAT_SETTINGS = [
        BillingSetting::SEAT_MODEL_RULES,
        BillingSetting::FRONTIER_SERVICES,
        BillingSetting::PLAN_MODELS,
        BillingSetting::SEAT_DEFAULT_CHAT,
        BillingSetting::SEAT_DEFAULT_MODELS,
    ];

    private KernelBrowser $client;

    /** @var array<string, string|null> the stored text of each setting before the test, null when there was no row */
    private array $settingsBefore = [];

    /** @var array<string, array{value: string, blocked: int}|null> capability → its global default before the test, null when there was no row */
    private array $defaultsBefore = [];

    /** @var array<string, string|false> variable name → its text before the test, false when it was not set */
    private array $pinsBefore = [];

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $widgetIds = [];

    /** @var array<string, int> row name → row id */
    private array $rowIds = [];

    /** @var array<string, string> row name → the id a client sends as `model` */
    private array $rowNames = [];

    /** @var array<string, string> catalog key → plan, as stored in the plan setting */
    private array $plans = [];

    private function switchTheSeatRuleOn(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();

        foreach (self::SEAT_SETTINGS as $setting) {
            $before = $this->connection()->fetchOne('SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, $setting->value]);
            $this->settingsBefore[$setting->value] = false === $before ? null : (string) $before;
            $this->store($setting, null);
        }

        $this->addRow('edu', 'chat', 0.5);
        $this->addRow('core', 'chat', 5.0);
        $this->addRow('pro', 'chat', 25.0);
        // An embedding row dearer than every chat row: the rule leaves its tag alone.
        $this->addRow('embedding', 'vectorize', 60.0);

        $this->store(BillingSetting::SEAT_MODEL_RULES, 'true');
        $this->store(BillingSetting::FRONTIER_SERVICES, 'test');
        $this->assign('edu', 'EDU');
        $this->assign('core', 'CORE');
        $this->store(BillingSetting::SEAT_DEFAULT_CHAT, (string) json_encode(['EDU' => 'test:'.$this->rowNames['edu'].':chat']));
        // The one starting model is the chat model of EDU. The models of the packages are rows of
        // real providers; a test that wants a level to start on more pins its own map of test rows.
        $this->pin(BillingSetting::SEAT_DEFAULT_MODELS, '{}');
        $this->em()->clear();
    }

    private function putEverythingBack(): void
    {
        $connection = $this->connection();
        foreach ($this->settingsBefore as $name => $value) {
            $this->store(BillingSetting::from($name), $value);
        }
        foreach ($this->pinsBefore as $name => $value) {
            if (false === $value) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name.'='.$value);
                $_ENV[$name] = $value;
            }
        }
        foreach ($this->defaultsBefore as $capability => $before) {
            $connection->executeStatement("DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'DEFAULTMODEL' AND BSETTING = ?", [$capability]);
            if (null !== $before) {
                $connection->executeStatement(
                    "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE, BLOCKED) VALUES (0, 'DEFAULTMODEL', ?, ?, ?)",
                    [$capability, $before['value'], $before['blocked']],
                );
            }
        }
        foreach ($this->widgetIds as $widgetId) {
            $connection->executeStatement('DELETE FROM BWIDGETS WHERE BID = ?', [$widgetId]);
        }
        foreach ($this->userIds as $userId) {
            $connection->executeStatement('DELETE FROM BPROMPTS WHERE BOWNERID = ?', [$userId]);
            $connection->executeStatement('DELETE FROM BUSELOG WHERE BUSERID = ?', [$userId]);
            $connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = ?', [$userId]);
            $connection->executeStatement('DELETE FROM BAPIKEYS WHERE BOWNERID = ?', [$userId]);
            $connection->executeStatement('DELETE FROM BUSER WHERE BID = ?', [$userId]);
        }
        foreach ($this->rowIds as $rowId) {
            $connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$rowId]);
        }
    }

    /** @return array{id: int, key: string, user: User} */
    private function account(string $level): array
    {
        $user = (new User())
            ->setMail('seat-rule-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('seat-rule-'.bin2hex(random_bytes(6)))
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->userIds[] = (int) $user->getId();

        // Made up here; it opens nothing outside this test database.
        $key = 'sk_'.bin2hex(random_bytes(20));
        $this->em()->persist((new ApiKey())
            ->setOwner($user)
            ->setKey($key)
            ->setStatus('active')
            ->setName('Seat rule test key')
            ->setScopes(['api']));
        $this->em()->flush();

        return ['id' => (int) $user->getId(), 'key' => $key, 'user' => $user];
    }

    /** Moves an account to another level, as a plan change does. */
    private function moveTo(int $userId, string $level): void
    {
        $this->connection()->executeStatement('UPDATE BUSER SET BUSERLEVEL = ? WHERE BID = ?', [$level, $userId]);
        $this->em()->clear();
    }

    private function widgetOf(User $owner): Widget
    {
        $widget = new Widget();
        $widget->setOwnerId((int) $owner->getId());
        $widget->setOwner($owner);
        $widget->setName('Seat rule widget');
        $widget->setTaskPromptTopic('general');
        $this->em()->persist($widget);
        $this->em()->flush();
        $this->widgetIds[] = (int) $widget->getId();

        return $widget;
    }

    /**
     * @param array<string, mixed> $json    the BJSON of the row, e.g. its features
     * @param float|null           $quality where the row stands among the rows of its tag, best first
     */
    private function addRow(string $name, string $tag, float $priceOut, array $json = [], ?string $providerId = null, ?float $quality = null): void
    {
        $model = (new Model())
            ->setService('test')
            ->setName('Seat rule '.$name)
            ->setTag($tag)
            ->setSelectable(1)
            ->setActive(1)
            ->setProviderId($providerId ?? 'seat-'.$name.'-'.bin2hex(random_bytes(4)))
            ->setPriceIn(0.1)
            ->setPriceOut($priceOut)
            ->setOutUnit('per1M');
        if ([] !== $json) {
            $model->setJson($json);
        }
        if (null !== $quality) {
            $model->setQuality($quality);
        }
        $this->em()->persist($model);
        $this->em()->flush();
        $this->rowIds[$name] = (int) $model->getId();
        $this->rowNames[$name] = $model->getProviderId();
    }

    /** Stores the lowest plan of a row's model: `EDU`, `CORE`, `PRO` or `NONE`. */
    private function assign(string $name, string $plan): void
    {
        $this->plans['test:'.strtolower($this->rowNames[$name])] = $plan;
        $this->store(BillingSetting::PLAN_MODELS, (string) json_encode($this->plans, \JSON_UNESCAPED_SLASHES));
    }

    private function row(string $name): Model
    {
        $model = $this->em()->find(Model::class, $this->rowIds[$name]);
        self::assertInstanceOf(Model::class, $model);

        return $model;
    }

    /** Makes this row the default of the installation for a capability, locked as the Policies page locks one or not. */
    private function setGlobalDefault(string $capability, int $modelId, bool $locked = false): void
    {
        $connection = $this->connection();
        if (!array_key_exists($capability, $this->defaultsBefore)) {
            $before = $connection->fetchAssociative("SELECT BVALUE, BLOCKED FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'DEFAULTMODEL' AND BSETTING = ?", [$capability]);
            $this->defaultsBefore[$capability] = false === $before ? null : ['value' => (string) $before['BVALUE'], 'blocked' => (int) $before['BLOCKED']];
        }

        $connection->executeStatement("DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'DEFAULTMODEL' AND BSETTING = ?", [$capability]);
        $connection->executeStatement(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE, BLOCKED) VALUES (0, 'DEFAULTMODEL', ?, ?, ?)",
            [$capability, (string) $modelId, $locked ? 1 : 0],
        );
        $this->em()->clear();
    }

    /** Sets the variable of a setting for the length of the test. */
    private function pin(BillingSetting $setting, string $value): void
    {
        $name = $setting->envVar();
        $this->pinsBefore[$name] ??= $_ENV[$name] ?? getenv($name);
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
    }

    /** Writes a stored setting past the entity manager, the way another process does. Null removes the row. */
    private function store(BillingSetting $setting, ?string $value): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, $setting->value]);
        if (null !== $value) {
            $connection->executeStatement(
                'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)',
                [BillingSetting::GROUP, $setting->value, $value],
            );
        }
    }

    /**
     * Sends JSON to a route and returns the decoded answer.
     *
     * @param array<string, mixed>  $payload
     * @param array<string, string> $server  extra request headers, e.g. the bearer key
     *
     * @return array<string, mixed>
     */
    private function sendJson(string $method, string $path, array $payload, array $server = []): array
    {
        $this->client->request($method, $path, server: $server + ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload));

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, 'Response was not JSON: '.$this->client->getResponse()->getContent());

        return $decoded;
    }

    /**
     * @param array<string, mixed> $classification
     */
    private function turn(int $userId, array $classification): ChatTurn
    {
        $message = (new Message())->setUserId($userId)->setText('hi');

        return new ChatTurn($message, [], $classification, [], null, null, new PerfTimer());
    }

    /**
     * @return list<string> the ids `GET /v1/models` lists for this key
     */
    private function listedModels(string $key): array
    {
        $this->client->request('GET', '/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$key]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);

        return array_column($body['data'], 'id');
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
