<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelRules;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\Message\Chat\ChatModelSelector;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;
use App\Service\Vision\VisionAttachmentEncoder;
use App\Tests\Support\SeatRuleStack;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The seat rule on every path that picks a model, through the real kernel
 * and the real settings table: the chat turn, the default, the public
 * `/v1/*` routes and the model list.
 *
 * The rule is stored as on for the length of a test and set back
 * afterwards. The models are three chat rows and an embedding row this
 * test writes, priced for the three classes; the catalog of the test
 * database is not asked. No request leaves the process: a refused call
 * ends before a provider is reached, and the rows belong to the test
 * provider.
 */
final class SeatModelEnforcementTest extends WebTestCase
{
    use SeatRuleStack;

    protected function setUp(): void
    {
        $this->switchTheSeatRuleOn();
    }

    protected function tearDown(): void
    {
        $this->putEverythingBack();
        parent::tearDown();
    }

    public function testTheChatTurnOfAnEduAccountSwapsAFrontierModelForTheSeatDefault(): void
    {
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $selector = new ChatModelSelector(
            static::getContainer()->get(ModelConfigService::class),
            static::getContainer()->get(ModelRepository::class),
            static::getContainer()->get(VisionAttachmentEncoder::class),
            new NullLogger(),
        );

        // "Again" replays the turn with the model the person picked.
        $picked = ['model_id' => $this->rowIds['frontier']];

        self::assertSame($this->rowIds['basic'], $selector->forStreamedTurn($this->turn($edu['id'], $picked))->modelId, 'the streamed turn of an EDU account');
        self::assertSame($this->rowIds['basic'], $selector->forBufferedTurn($this->turn($edu['id'], $picked))->modelId, 'the buffered turn of an EDU account');
        self::assertSame($this->rowIds['basic'], $selector->forStreamedTurn($this->turn($edu['id'], ['override_model_id' => $this->rowIds['regular']]))->modelId, 'a model a widget names');
        self::assertSame($this->rowIds['basic'], $selector->forStreamedTurn($this->turn($edu['id'], []))->modelId, 'no model named: the seat default');
        self::assertSame($this->rowIds['frontier'], $selector->forStreamedTurn($this->turn($pro['id'], $picked))->modelId, 'a PRO account keeps the model it picked');
    }

    public function testChatCompletionsAnswerAnEduKeyWith403ModelNotInPlan(): void
    {
        $edu = $this->account('EDU');

        $body = $this->post($edu['key'], '/v1/chat/completions', [
            'model' => $this->rowNames['frontier'],
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['error']['code']);
        self::assertSame('model', $body['error']['param']);
        self::assertStringContainsString('not included in your plan', $body['error']['message']);
        self::assertSame(
            'The model `'.$this->rowNames['frontier'].'` is not included in your plan. It is available on PRO.',
            $body['error']['message'],
        );
    }

    public function testMessagesAnswerAnEduKeyWith403(): void
    {
        $edu = $this->account('EDU');
        static::getContainer()->get(ConfigRepository::class)
            ->setValue($edu['id'], MessagesGatewayConfig::CONFIG_GROUP, MessagesGatewayConfig::KEY_ENABLED, '1');

        $body = $this->post($edu['key'], '/v1/messages', [
            'model' => $this->rowNames['frontier'],
            'max_tokens' => 16,
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('permission_error', $body['error']['type']);
        self::assertStringContainsString('not included in your plan', $body['error']['message']);
        self::assertStringContainsString('It is available on PRO.', $body['error']['message']);
    }

    public function testTheModelListOfAnEduKeyHoldsNoRegularAndNoFrontierRow(): void
    {
        $listed = $this->listedModels($this->account('EDU')['key']);

        self::assertContains($this->rowNames['basic'], $listed);
        self::assertNotContains($this->rowNames['regular'], $listed);
        self::assertNotContains($this->rowNames['frontier'], $listed);
        self::assertContains($this->rowNames['embedding'], $listed, 'an embedding row is never refused, whatever it costs');
    }

    public function testCoreGetsARegularRowAndIsRefusedAFrontierOne(): void
    {
        $core = $this->account('CORE');

        $listed = $this->listedModels($core['key']);
        self::assertContains($this->rowNames['basic'], $listed);
        self::assertContains($this->rowNames['regular'], $listed);
        self::assertNotContains($this->rowNames['frontier'], $listed);

        $body = $this->post($core['key'], '/v1/chat/completions', [
            'model' => $this->rowNames['frontier'],
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['error']['code']);
        self::assertStringContainsString('It is available on PRO.', $body['error']['message']);

        $policy = static::getContainer()->get(GroupPolicyService::class);
        self::assertTrue($policy->isModelAllowed($core['id'], $this->rowIds['regular'], 'CHAT'));
        self::assertFalse($policy->isModelAllowed($core['id'], $this->rowIds['frontier'], 'CHAT'));
        // No model named: the default of a CORE account is a row its seat reaches.
        self::assertNotSame($this->rowIds['frontier'], static::getContainer()->get(ModelConfigService::class)->getDefaultModel('CHAT', $core['id']));
    }

    /** @return iterable<string, array{string}> */
    public static function levelsWithoutALimit(): iterable
    {
        foreach (['NEW', 'PRO', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'] as $level) {
            yield $level => [$level];
        }
    }

    #[DataProvider('levelsWithoutALimit')]
    public function testEveryOtherLevelGetsEverything(string $level): void
    {
        $account = $this->account($level);
        $policy = static::getContainer()->get(GroupPolicyService::class);
        $guard = static::getContainer()->get(ModelAllowListGuard::class);

        foreach (['basic', 'regular', 'frontier'] as $class) {
            self::assertTrue($policy->isModelAllowed($account['id'], $this->rowIds[$class], 'CHAT'), $level.' '.$class);
            $guard->assertAllowed($account['id'], $this->row($class), $this->rowNames[$class]);
        }
        $rows = array_map(fn (string $class): array => ['id' => $this->rowIds[$class], 'service' => 'test', 'providerId' => $this->rowNames[$class], 'tag' => 'chat'], ['basic', 'regular', 'frontier']);
        self::assertSame($rows, $policy->filterModelsByAllowList($account['id'], $rows));

        // An API key is part of a paid plan, so a NEW account has no model list to ask for.
        if ('NEW' !== $level) {
            $listed = $this->listedModels($account['key']);
            self::assertContains($this->rowNames['regular'], $listed);
            self::assertContains($this->rowNames['frontier'], $listed);
        }
    }

    public function testALockedFrontierDefaultIsNotUsedForEdu(): void
    {
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $config = static::getContainer()->get(ConfigRepository::class);
        // A lock counts for an account that is under group policies.
        foreach ([$edu['id'], $pro['id']] as $userId) {
            $config->setValue($userId, 'IAM', 'GROUPS_ENABLED', '1');
            $config->setValue($userId, 'IAM', 'GROUP_POLICIES_ENABLED', '1');
        }
        $this->setGlobalDefault('CHAT', $this->rowIds['frontier'], locked: true);

        $models = static::getContainer()->get(ModelConfigService::class);

        self::assertSame($this->rowIds['frontier'], $models->getDefaultModel('CHAT', $pro['id']), 'the lock holds for a PRO account');
        self::assertSame($this->rowIds['basic'], $models->getDefaultModel('CHAT', $edu['id']), 'the seat default applies');
        self::assertNotSame($this->rowIds['frontier'], $models->getConfiguredDefaultModel('CHAT', $edu['id']));
        self::assertSame($this->rowIds['basic'], $models->reportedDefault('CHAT', $edu['id'])['id'], 'the settings page names the model that answers');
        // Naming the locked default over the API does not get around the seat.
        self::assertFalse(static::getContainer()->get(ModelAllowListGuard::class)->isAllowed($edu['id'], $this->rowIds['frontier'], 'CHAT'));
        self::assertTrue(static::getContainer()->get(ModelAllowListGuard::class)->isAllowed($pro['id'], $this->rowIds['frontier'], 'CHAT'));
    }

    public function testTheSeatDefaultIsResolvedWhenAModelIsNeededAndNothingIsWritten(): void
    {
        $this->setGlobalDefault('CHAT', $this->rowIds['frontier']);
        $edu = $this->account('EDU');
        $models = static::getContainer()->get(ModelConfigService::class);

        self::assertSame($this->rowIds['basic'], $models->getDefaultModel('CHAT', $edu['id']));
        self::assertSame(
            (string) $this->rowIds['frontier'],
            (string) $this->connection()->fetchOne("SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'DEFAULTMODEL' AND BSETTING = 'CHAT'"),
            'the default of the installation is unchanged',
        );
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL'", [$edu['id']]), 'no personal setting is written');

        // The account moves to PRO: the default of the installation applies at once.
        $this->connection()->executeStatement("UPDATE BUSER SET BUSERLEVEL = 'PRO' WHERE BID = ?", [$edu['id']]);
        $this->em()->clear();
        self::assertSame($this->rowIds['frontier'], $models->getDefaultModel('CHAT', $edu['id']));
    }

    public function testAnInternalDefaultTheSeatDoesNotReachIsSwappedForOneItReaches(): void
    {
        // The sorter is a chat row too. An installation that sorts with a frontier row gives EDU a row its seat reaches.
        $this->setGlobalDefault('SORT', $this->rowIds['frontier']);
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $models = static::getContainer()->get(ModelConfigService::class);
        $policy = static::getContainer()->get(GroupPolicyService::class);

        $sorter = $models->getDefaultModel('SORT', $edu['id']);

        self::assertNotNull($sorter, 'a turn never ends without a model');
        self::assertNotSame($this->rowIds['frontier'], $sorter);
        self::assertTrue($policy->isModelAllowed($edu['id'], (int) $sorter, 'SORT'));
        self::assertSame($this->rowIds['frontier'], $models->getDefaultModel('SORT', $pro['id']));
    }

    public function testAGroupAllowListStillNarrowsWhatTheSeatAllows(): void
    {
        $core = $this->account('CORE');
        static::getContainer()->get(ConfigRepository::class)->setValue(
            $core['id'],
            'MODELS',
            'ALLOWED',
            (string) json_encode(['test:'.$this->rowNames['basic'].':chat']),
        );

        $guard = static::getContainer()->get(ModelAllowListGuard::class);
        $policy = static::getContainer()->get(GroupPolicyService::class);

        self::assertTrue($policy->isModelAllowed($core['id'], $this->rowIds['basic'], 'CHAT'));
        self::assertFalse($policy->isModelAllowed($core['id'], $this->rowIds['regular'], 'CHAT'), 'the seat reaches it, the allow-list does not hold it');

        try {
            $guard->assertAllowed($core['id'], $this->row('regular'), $this->rowNames['regular']);
            self::fail('The allow-list did not refuse the regular row.');
        } catch (ModelNotAllowedException $e) {
            self::assertNotInstanceOf(ModelNotInPlanException::class, $e, 'the allow-list refused it, not the plan');
            self::assertSame('model_not_allowed', $e->errorCode());
        }
        try {
            $guard->assertAllowed($core['id'], $this->row('frontier'), $this->rowNames['frontier']);
            self::fail('The seat did not refuse the frontier row.');
        } catch (ModelNotAllowedException $e) {
            self::assertInstanceOf(ModelNotInPlanException::class, $e, 'the seat is asked first');
            self::assertSame('model_not_in_plan', $e->errorCode());
        }

        $listed = $this->listedModels($core['key']);
        self::assertContains($this->rowNames['basic'], $listed);
        self::assertNotContains($this->rowNames['regular'], $listed);
        self::assertNotContains($this->rowNames['frontier'], $listed);
    }

    public function testSwitchedOffTheRuleIsLiftedFromTheNextRequest(): void
    {
        $edu = $this->account('EDU');
        // One kernel answers every request, as a worker that stays in memory does. Without
        // this the test client builds a new container per request, and a value that was
        // never forgotten would go unnoticed.
        $this->client->disableReboot();
        $rules = static::getContainer()->get(SeatModelRules::class);

        self::assertNotContains($this->rowNames['frontier'], $this->listedModels($edu['key']));

        // An administrator, or another node, switches the rule off.
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');

        $listed = $this->listedModels($edu['key']);
        self::assertSame($rules, static::getContainer()->get(SeatModelRules::class), 'the same service answered both requests');
        self::assertContains($this->rowNames['regular'], $listed);
        self::assertContains($this->rowNames['frontier'], $listed, 'the next request reads the row as it is now');

        // And on again: the request after that is limited again.
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'true');
        self::assertNotContains($this->rowNames['frontier'], $this->listedModels($edu['key']));
    }

    public function testWithoutAStoredSwitchNothingIsRefused(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, null);
        $edu = $this->account('EDU');

        self::assertContains($this->rowNames['frontier'], $this->listedModels($edu['key']), 'the default in code is off');
        self::assertTrue(static::getContainer()->get(GroupPolicyService::class)->isModelAllowed($edu['id'], $this->rowIds['frontier'], 'CHAT'));
    }

    public function testTheVariableWinsOverTheStoredClassMap(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_CLASSES, '{"EDU":["basic"]}');
        $this->pin(BillingSetting::SEAT_MODEL_CLASSES, '{"EDU":["basic","regular"]}');
        $edu = $this->account('EDU');

        $listed = $this->listedModels($edu['key']);
        self::assertContains($this->rowNames['regular'], $listed, 'the variable gives EDU the regular class, whatever is stored');
        self::assertNotContains($this->rowNames['frontier'], $listed);
    }

    public function testAVariableThatDoesNotParseNeitherOpensNorClosesEveryModel(): void
    {
        $this->pin(BillingSetting::SEAT_MODEL_CLASSES, '{broken');
        $edu = $this->account('EDU');

        $listed = $this->listedModels($edu['key']);
        self::assertContains($this->rowNames['basic'], $listed, 'not every model is closed');
        self::assertNotContains($this->rowNames['regular'], $listed, 'the default in code applies: EDU reaches basic only');
        self::assertNotContains($this->rowNames['frontier'], $listed, 'not every model is open');
    }

    public function testThePlansAnswerNamesTheModelClassesOfEachPlan(): void
    {
        $classes = $this->modelClassesOfThePlans();

        self::assertSame(['basic'], $classes['EDU']);
        self::assertSame(['basic', 'regular'], $classes['CORE']);
        self::assertSame(['basic', 'regular', 'frontier'], $classes['PRO']);
        self::assertSame(['basic', 'regular', 'frontier'], $classes['TEAM']);
    }

    public function testThePlansAnswerFollowsThePinnedClassMap(): void
    {
        $this->pin(BillingSetting::SEAT_MODEL_CLASSES, '{"EDU":["regular","basic"]}');

        $classes = $this->modelClassesOfThePlans();

        self::assertSame(['basic', 'regular'], $classes['EDU'], 'cheapest first, whatever the order in the variable');
        self::assertSame(['basic', 'regular', 'frontier'], $classes['CORE'], 'a level the pinned map leaves out reaches every class');
    }

    public function testThePlansAnswerSaysNothingAboutModelsWhileTheRuleIsOff(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');

        $classes = $this->modelClassesOfThePlans();

        self::assertNotSame([], $classes);
        foreach ($classes as $plan => $ofPlan) {
            self::assertNull($ofPlan, $plan);
        }
    }

    /**
     * @return array<string, list<string>|null> plan id → its `modelClasses`
     */
    private function modelClassesOfThePlans(): array
    {
        $this->client->request('GET', '/api/v1/subscription/plans');
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);
        $classes = [];
        foreach ($body['plans'] as $plan) {
            self::assertArrayHasKey('modelClasses', $plan);
            $classes[$plan['id']] = $plan['modelClasses'];
        }

        return $classes;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function post(string $key, string $path, array $payload): array
    {
        return $this->sendJson('POST', $path, $payload, ['HTTP_AUTHORIZATION' => 'Bearer '.$key]);
    }
}
