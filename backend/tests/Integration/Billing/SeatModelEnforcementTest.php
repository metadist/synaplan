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
 * `/v1/*` routes, the model list and the plans answer.
 *
 * The rule is stored as on for the length of a test and set back
 * afterwards. The models are three chat rows and an embedding row this
 * test writes, of the test provider, which is the one frontier service:
 * `edu` is assigned to EDU, `core` to CORE, and `pro` to no plan, so it is
 * for PRO only. The catalog of the test database is not asked. No request
 * leaves the process: a refused call ends before a provider is reached,
 * and the rows belong to the test provider.
 */
final class SeatModelEnforcementTest extends WebTestCase
{
    use SeatRuleStack;

    /** The chat rows this test writes, most capable first, as the plans answer orders them. */
    private const CHAT_ROWS = ['pro', 'core', 'edu'];

    protected function setUp(): void
    {
        $this->switchTheSeatRuleOn();
    }

    protected function tearDown(): void
    {
        $this->putEverythingBack();
        parent::tearDown();
    }

    public function testTheChatTurnOfAnEduAccountSwapsAProModelForTheSeatDefault(): void
    {
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $selector = $this->chatModelSelector();

        // "Again" replays the turn with the model the person picked.
        $picked = ['model_id' => $this->rowIds['pro']];

        self::assertSame($this->rowIds['edu'], $selector->forStreamedTurn($this->turn($edu['id'], $picked))->modelId, 'the streamed turn of an EDU account');
        self::assertSame($this->rowIds['edu'], $selector->forBufferedTurn($this->turn($edu['id'], $picked))->modelId, 'the buffered turn of an EDU account');
        self::assertSame($this->rowIds['edu'], $selector->forStreamedTurn($this->turn($edu['id'], ['override_model_id' => $this->rowIds['core']]))->modelId, 'a model a widget names');
        self::assertSame($this->rowIds['edu'], $selector->forStreamedTurn($this->turn($edu['id'], []))->modelId, 'no model named: the seat default');
        self::assertSame($this->rowIds['pro'], $selector->forStreamedTurn($this->turn($pro['id'], $picked))->modelId, 'a PRO account keeps the model it picked');
    }

    public function testChatCompletionsAnswerAnEduKeyWith403ModelNotInPlan(): void
    {
        $edu = $this->account('EDU');

        $body = $this->post($edu['key'], '/v1/chat/completions', [
            'model' => $this->rowNames['pro'],
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['error']['code']);
        self::assertSame('model', $body['error']['param']);
        self::assertStringContainsString('not included in your plan', $body['error']['message']);
        self::assertSame(
            'The model `'.$this->rowNames['pro'].'` is not included in your plan. It is available on PRO.',
            $body['error']['message'],
        );
    }

    public function testMessagesAnswerAnEduKeyWith403(): void
    {
        $edu = $this->account('EDU');
        static::getContainer()->get(ConfigRepository::class)
            ->setValue($edu['id'], MessagesGatewayConfig::CONFIG_GROUP, MessagesGatewayConfig::KEY_ENABLED, '1');

        $body = $this->post($edu['key'], '/v1/messages', [
            'model' => $this->rowNames['pro'],
            'max_tokens' => 16,
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('permission_error', $body['error']['type']);
        self::assertStringContainsString('not included in your plan', $body['error']['message']);
        self::assertStringContainsString('It is available on PRO.', $body['error']['message']);
    }

    public function testTheModelListOfAnEduKeyHoldsNeitherTheCoreNorTheProModel(): void
    {
        $listed = $this->listedModels($this->account('EDU')['key']);

        self::assertContains($this->rowNames['edu'], $listed);
        self::assertNotContains($this->rowNames['core'], $listed);
        self::assertNotContains($this->rowNames['pro'], $listed);
        self::assertContains($this->rowNames['embedding'], $listed, 'an embedding row has no plan and is never refused, whatever it costs');
    }

    public function testCoreGetsTheCoreModelButNotTheProModel(): void
    {
        $core = $this->account('CORE');

        $listed = $this->listedModels($core['key']);
        self::assertContains($this->rowNames['edu'], $listed, 'a plan reaches the models of the plans below it');
        self::assertContains($this->rowNames['core'], $listed);
        self::assertNotContains($this->rowNames['pro'], $listed);

        $body = $this->post($core['key'], '/v1/chat/completions', [
            'model' => $this->rowNames['pro'],
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['error']['code']);
        self::assertStringContainsString('It is available on PRO.', $body['error']['message']);

        $policy = static::getContainer()->get(GroupPolicyService::class);
        self::assertTrue($policy->isModelAllowed($core['id'], $this->rowIds['core'], 'CHAT'));
        self::assertFalse($policy->isModelAllowed($core['id'], $this->rowIds['pro'], 'CHAT'));
        // No model named: the default of a CORE account is a row its seat reaches.
        self::assertNotSame($this->rowIds['pro'], static::getContainer()->get(ModelConfigService::class)->getDefaultModel('CHAT', $core['id']));
    }

    public function testProGetsEveryModelAPlanIsOfferedForAndNotOneThatNoPlanIsOfferedFor(): void
    {
        $this->assign('core', 'NONE');
        $pro = $this->account('PRO');
        $policy = static::getContainer()->get(GroupPolicyService::class);

        $listed = $this->listedModels($pro['key']);
        self::assertContains($this->rowNames['edu'], $listed);
        self::assertContains($this->rowNames['pro'], $listed, 'a model no plan is assigned is for PRO');
        self::assertNotContains($this->rowNames['core'], $listed, 'no seat reaches a model that is offered to none');
        self::assertContains($this->rowNames['embedding'], $listed);

        self::assertTrue($policy->isModelAllowed($pro['id'], $this->rowIds['pro'], 'CHAT'));
        self::assertFalse($policy->isModelAllowed($pro['id'], $this->rowIds['core'], 'CHAT'));
    }

    /** @return iterable<string, array{string}> */
    public static function levelsWithoutALimit(): iterable
    {
        foreach (['NEW', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'] as $level) {
            yield $level => [$level];
        }
    }

    #[DataProvider('levelsWithoutALimit')]
    public function testEveryLevelThatIsNoSeatGetsEverything(string $level): void
    {
        // Even a model that no seat is offered.
        $this->assign('pro', 'NONE');
        $account = $this->account($level);
        $policy = static::getContainer()->get(GroupPolicyService::class);
        $guard = static::getContainer()->get(ModelAllowListGuard::class);

        foreach (self::CHAT_ROWS as $name) {
            self::assertTrue($policy->isModelAllowed($account['id'], $this->rowIds[$name], 'CHAT'), $level.' '.$name);
            $guard->assertAllowed($account['id'], $this->row($name), $this->rowNames[$name]);
        }
        $rows = array_map(fn (string $name): array => ['id' => $this->rowIds[$name], 'service' => 'test', 'providerId' => $this->rowNames[$name], 'tag' => 'chat'], self::CHAT_ROWS);
        self::assertSame($rows, $policy->filterModelsByAllowList($account['id'], $rows));

        // An API key is part of a paid plan, so a NEW account has no model list to ask for.
        if ('NEW' !== $level) {
            $listed = $this->listedModels($account['key']);
            self::assertContains($this->rowNames['core'], $listed);
            self::assertContains($this->rowNames['pro'], $listed);
        }
    }

    public function testAModelOfAServiceThatIsNoFrontierServiceIsOpenToEverySeat(): void
    {
        // The variable names the frontier services, whatever is stored: the test provider is not one of them now.
        $this->pin(BillingSetting::FRONTIER_SERVICES, 'openai,anthropic');
        $edu = $this->account('EDU');

        $listed = $this->listedModels($edu['key']);
        foreach (self::CHAT_ROWS as $name) {
            self::assertContains($this->rowNames[$name], $listed, $name);
        }
        self::assertTrue(static::getContainer()->get(GroupPolicyService::class)->isModelAllowed($edu['id'], $this->rowIds['pro'], 'CHAT'));
        self::assertSame($this->rowIds['pro'], $this->chatModelSelector()->forStreamedTurn($this->turn($edu['id'], ['model_id' => $this->rowIds['pro']]))->modelId, 'the chat turn keeps the model the person picked');
        self::assertSame([], $this->ours($this->frontierModelsOfThePlans()['EDU']), 'and the plans answer counts none of them as a frontier model');
    }

    public function testALockedProDefaultIsNotUsedForEdu(): void
    {
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $config = static::getContainer()->get(ConfigRepository::class);
        // A lock counts for an account that is under group policies.
        foreach ([$edu['id'], $pro['id']] as $userId) {
            $config->setValue($userId, 'IAM', 'GROUPS_ENABLED', '1');
            $config->setValue($userId, 'IAM', 'GROUP_POLICIES_ENABLED', '1');
        }
        $this->setGlobalDefault('CHAT', $this->rowIds['pro'], locked: true);

        $models = static::getContainer()->get(ModelConfigService::class);

        self::assertSame($this->rowIds['pro'], $models->getDefaultModel('CHAT', $pro['id']), 'the lock holds for a PRO account');
        self::assertSame($this->rowIds['edu'], $models->getDefaultModel('CHAT', $edu['id']), 'the seat default applies');
        self::assertNotSame($this->rowIds['pro'], $models->getConfiguredDefaultModel('CHAT', $edu['id']));
        self::assertSame($this->rowIds['edu'], $models->reportedDefault('CHAT', $edu['id'])['id'], 'the settings page names the model that answers');
        // Naming the locked default over the API does not get around the seat.
        self::assertFalse(static::getContainer()->get(ModelAllowListGuard::class)->isAllowed($edu['id'], $this->rowIds['pro'], 'CHAT'));
        self::assertTrue(static::getContainer()->get(ModelAllowListGuard::class)->isAllowed($pro['id'], $this->rowIds['pro'], 'CHAT'));
    }

    public function testTheSeatDefaultIsResolvedWhenAModelIsNeededAndNothingIsWritten(): void
    {
        $this->setGlobalDefault('CHAT', $this->rowIds['pro']);
        $edu = $this->account('EDU');
        $models = static::getContainer()->get(ModelConfigService::class);

        self::assertSame($this->rowIds['edu'], $models->getDefaultModel('CHAT', $edu['id']));
        self::assertSame(
            (string) $this->rowIds['pro'],
            (string) $this->connection()->fetchOne("SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'DEFAULTMODEL' AND BSETTING = 'CHAT'"),
            'the default of the installation is unchanged',
        );
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL'", [$edu['id']]), 'no personal setting is written');

        // The account moves to PRO: the default of the installation applies at once.
        $this->connection()->executeStatement("UPDATE BUSER SET BUSERLEVEL = 'PRO' WHERE BID = ?", [$edu['id']]);
        $this->em()->clear();
        self::assertSame($this->rowIds['pro'], $models->getDefaultModel('CHAT', $edu['id']));
    }

    public function testAnInternalDefaultTheSeatDoesNotReachIsSwappedForOneItReaches(): void
    {
        // The sorter is a chat row too. An installation that sorts with a PRO model gives EDU a row its seat reaches.
        $this->setGlobalDefault('SORT', $this->rowIds['pro']);
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $models = static::getContainer()->get(ModelConfigService::class);
        $policy = static::getContainer()->get(GroupPolicyService::class);

        $sorter = $models->getDefaultModel('SORT', $edu['id']);

        self::assertNotNull($sorter, 'a turn never ends without a model');
        self::assertNotSame($this->rowIds['pro'], $sorter);
        self::assertTrue($policy->isModelAllowed($edu['id'], (int) $sorter, 'SORT'));
        self::assertSame($this->rowIds['pro'], $models->getDefaultModel('SORT', $pro['id']));
    }

    public function testAGroupAllowListStillNarrowsWhatTheSeatAllows(): void
    {
        $core = $this->account('CORE');
        static::getContainer()->get(ConfigRepository::class)->setValue(
            $core['id'],
            'MODELS',
            'ALLOWED',
            (string) json_encode(['test:'.$this->rowNames['edu'].':chat']),
        );

        $guard = static::getContainer()->get(ModelAllowListGuard::class);
        $policy = static::getContainer()->get(GroupPolicyService::class);

        self::assertTrue($policy->isModelAllowed($core['id'], $this->rowIds['edu'], 'CHAT'));
        self::assertFalse($policy->isModelAllowed($core['id'], $this->rowIds['core'], 'CHAT'), 'the seat reaches it, the allow-list does not hold it');

        try {
            $guard->assertAllowed($core['id'], $this->row('core'), $this->rowNames['core']);
            self::fail('The allow-list did not refuse the core model.');
        } catch (ModelNotAllowedException $e) {
            self::assertNotInstanceOf(ModelNotInPlanException::class, $e, 'the allow-list refused it, not the plan');
            self::assertSame('model_not_allowed', $e->errorCode());
        }
        try {
            $guard->assertAllowed($core['id'], $this->row('pro'), $this->rowNames['pro']);
            self::fail('The seat did not refuse the pro model.');
        } catch (ModelNotAllowedException $e) {
            self::assertInstanceOf(ModelNotInPlanException::class, $e, 'the seat is asked first');
            self::assertSame('model_not_in_plan', $e->errorCode());
        }

        $listed = $this->listedModels($core['key']);
        self::assertContains($this->rowNames['edu'], $listed);
        self::assertNotContains($this->rowNames['core'], $listed);
        self::assertNotContains($this->rowNames['pro'], $listed);
    }

    public function testSwitchedOffTheRuleIsLiftedFromTheNextRequest(): void
    {
        $edu = $this->account('EDU');
        // One kernel answers every request, as a worker that stays in memory does. Without
        // this the test client builds a new container per request, and a value that was
        // never forgotten would go unnoticed.
        $this->client->disableReboot();
        $rules = static::getContainer()->get(SeatModelRules::class);

        self::assertNotContains($this->rowNames['pro'], $this->listedModels($edu['key']));

        // An administrator, or another node, switches the rule off.
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');

        $listed = $this->listedModels($edu['key']);
        self::assertSame($rules, static::getContainer()->get(SeatModelRules::class), 'the same service answered both requests');
        self::assertContains($this->rowNames['core'], $listed);
        self::assertContains($this->rowNames['pro'], $listed, 'the next request reads the row as it is now');

        // And on again: the request after that is limited again.
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'true');
        self::assertNotContains($this->rowNames['pro'], $this->listedModels($edu['key']));
    }

    public function testWithoutAStoredSwitchNothingIsRefused(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, null);
        $edu = $this->account('EDU');

        self::assertContains($this->rowNames['pro'], $this->listedModels($edu['key']), 'the default in code is off');
        self::assertTrue(static::getContainer()->get(GroupPolicyService::class)->isModelAllowed($edu['id'], $this->rowIds['pro'], 'CHAT'));
    }

    public function testTheVariableWinsOverTheStoredPlanModels(): void
    {
        // Stored: the core model is for CORE. The variable gives it to EDU.
        $this->pin(BillingSetting::PLAN_MODELS, $this->plansOf(['edu' => 'EDU', 'core' => 'EDU']));
        $edu = $this->account('EDU');

        $listed = $this->listedModels($edu['key']);
        self::assertContains($this->rowNames['edu'], $listed);
        self::assertContains($this->rowNames['core'], $listed, 'the variable gives EDU the core model, whatever is stored');
        self::assertNotContains($this->rowNames['pro'], $listed);
    }

    public function testAVariableThatDoesNotParseNeitherOpensNorClosesEveryModel(): void
    {
        $this->pin(BillingSetting::PLAN_MODELS, '{broken');
        $edu = $this->account('EDU');

        $listed = $this->listedModels($edu['key']);
        self::assertContains($this->rowNames['edu'], $listed, 'not every model is closed: the stored plans apply');
        self::assertNotContains($this->rowNames['core'], $listed);
        self::assertNotContains($this->rowNames['pro'], $listed, 'not every model is open');
    }

    public function testAVariableWithAPlanThatDoesNotExistGivesTheDefaultInCodeAndOpensNothing(): void
    {
        $this->pin(BillingSetting::PLAN_MODELS, $this->plansOf(['edu' => 'EDU', 'core' => 'GOLD']));
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');

        // The default in code names no model of the test provider, so each of them is for PRO only.
        $listed = $this->listedModels($edu['key']);
        foreach (self::CHAT_ROWS as $name) {
            self::assertNotContains($this->rowNames[$name], $listed, $name);
        }
        self::assertContains($this->rowNames['embedding'], $listed, 'a model without a plan is still reached');
        $listed = $this->listedModels($pro['key']);
        foreach (self::CHAT_ROWS as $name) {
            self::assertContains($this->rowNames[$name], $listed, $name);
        }
    }

    public function testThePlansAnswerNamesTheFrontierModelsOfEachPlan(): void
    {
        $models = $this->frontierModelsOfThePlans();

        self::assertSame(['Seat rule edu'], $models['EDU']);
        self::assertSame(['Seat rule core', 'Seat rule edu'], $models['CORE'], 'a plan lists the models of the plans below it, most capable first');
        self::assertSame(['Seat rule pro', 'Seat rule core', 'Seat rule edu'], $this->ours($models['PRO']));
        self::assertSame(['Seat rule pro', 'Seat rule core', 'Seat rule edu'], $this->ours($models['TEAM']));
        self::assertNotContains('Seat rule embedding', $models['PRO'], 'only chat models are listed');
    }

    public function testThePlansAnswerFollowsThePinnedPlanModels(): void
    {
        $this->pin(BillingSetting::PLAN_MODELS, $this->plansOf(['pro' => 'CORE', 'core' => 'NONE']));

        $models = $this->frontierModelsOfThePlans();

        self::assertSame([], $models['EDU'], 'the pin replaces the stored plans: no model is for EDU now');
        self::assertSame(['Seat rule pro'], $models['CORE']);
        self::assertSame(['Seat rule pro', 'Seat rule edu'], $this->ours($models['PRO']), 'a model the pin does not name is for PRO, and no seat gets a model offered to none');
        self::assertSame(['Seat rule pro', 'Seat rule core', 'Seat rule edu'], $this->ours($models['TEAM']), 'a level that is no seat reaches every model');
    }

    public function testThePlansAnswerSaysNothingAboutModelsWhileTheRuleIsOff(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');

        $models = $this->frontierModelsOfThePlans();

        self::assertNotSame([], $models);
        foreach ($models as $plan => $ofPlan) {
            self::assertNull($ofPlan, $plan);
        }
    }

    /**
     * @return array<string, list<string>|null> plan id → its `frontierModels`
     */
    private function frontierModelsOfThePlans(): array
    {
        $this->client->request('GET', '/api/v1/subscription/plans');
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);
        $models = [];
        foreach ($body['plans'] as $plan) {
            self::assertArrayHasKey('frontierModels', $plan);
            $models[$plan['id']] = $plan['frontierModels'];
        }

        return $models;
    }

    /**
     * The names of a plan that belong to the chat rows of this test, in
     * their order. The test database has chat rows of the test provider
     * of its own, which a plan without a limit lists as well.
     *
     * @param list<string>|null $names
     *
     * @return list<string>
     */
    private function ours(?array $names): array
    {
        self::assertNotNull($names);
        $ours = array_map(static fn (string $name): string => 'Seat rule '.$name, self::CHAT_ROWS);

        return array_values(array_intersect($names, $ours));
    }

    /**
     * The plan setting as JSON, for rows of this test by their name.
     *
     * @param array<string, string> $plans row name → plan
     */
    private function plansOf(array $plans): string
    {
        $byKey = [];
        foreach ($plans as $name => $plan) {
            $byKey['test:'.$this->rowNames[$name]] = $plan;
        }

        return (string) json_encode($byKey, \JSON_UNESCAPED_SLASHES);
    }

    private function chatModelSelector(): ChatModelSelector
    {
        return new ChatModelSelector(
            static::getContainer()->get(ModelConfigService::class),
            static::getContainer()->get(ModelRepository::class),
            static::getContainer()->get(VisionAttachmentEncoder::class),
            new NullLogger(),
        );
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
