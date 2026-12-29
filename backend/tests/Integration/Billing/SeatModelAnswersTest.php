<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\AI\Pipeline\AiCallRefusedException;
use App\AI\Pipeline\Hook\SeatModelHook;
use App\AI\Provider\TestProvider;
use App\AI\Service\AiFacade;
use App\AI\Service\ProviderRegistry;
use App\Service\Agent\AssistantAliasResolver;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelRules;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\NoModelInPlanException;
use App\Service\ModelConfigService;
use App\Tests\Support\SeatRuleStack;
use App\Tests\Trait\AuthenticatedTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an account on a seat is told and what it may store, where the
 * answer names a model: the model of a task prompt, the
 * answer of "apply the recommended models", and the call of a step that
 * found no model at all.
 *
 * Each case is driven through the real kernel, by its route where it has
 * one, and each has its counterpart with the rule switched off, where the
 * answer is the one of before.
 *
 * Every model here is a row of the test provider, which answers inside
 * the process. The one case that lets a call run first checks that it
 * goes to that provider, so no request can leave the process.
 */
final class SeatModelAnswersTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SeatRuleStack;

    private const REFUSAL = 'is not included in your plan';

    protected function setUp(): void
    {
        $this->switchTheSeatRuleOn();
        foreach (['CHAT', 'ANALYZE', 'SORT'] as $capability) {
            $this->setGlobalDefault($capability, $this->rowIds['edu']);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $userId) {
            $this->connection()->executeStatement('DELETE FROM BPROMPTMETA WHERE BPROMPTID IN (SELECT BID FROM BPROMPTS WHERE BOWNERID = ?)', [$userId]);
        }
        $this->putEverythingBack();
        parent::tearDown();
    }

    public function testATaskPromptDoesNotStoreAModelAboveTheSeatOfItsOwner(): void
    {
        $edu = $this->account('EDU');
        $this->authenticateClient($this->client, $edu['user']);

        foreach (['core', 'pro'] as $name) {
            $body = $this->sendJson('POST', '/api/v1/prompts', $this->prompt('seat-'.$name, $this->rowIds[$name]));

            self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus(), $name);
            self::assertSame('model_not_in_plan', $body['code']);
            self::assertStringContainsString(self::REFUSAL, $body['error']);
        }
        self::assertSame([], $this->storedModels($edu['id']), 'no prompt was stored');

        // A model the seat reaches is stored, and so is a row without a plan: what the prompt is used for decides that later.
        $created = $this->sendJson('POST', '/api/v1/prompts', $this->prompt('seat-edu', $this->rowIds['edu']));
        self::assertSame(Response::HTTP_CREATED, $this->httpStatus(), (string) json_encode($created));
        $this->sendJson('POST', '/api/v1/prompts', $this->prompt('seat-embedding', $this->rowIds['embedding']));
        self::assertNotSame(Response::HTTP_FORBIDDEN, $this->httpStatus(), 'a row without a plan is not refused by the seat');

        // The same on an update: the stored model stays.
        $promptId = (int) $created['prompt']['id'];
        $body = $this->sendJson('PUT', '/api/v1/prompts/'.$promptId, ['metadata' => ['aiModel' => $this->rowIds['pro']]]);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['code']);
        self::assertStringContainsString(self::REFUSAL, $body['error']);
        self::assertSame((string) $this->rowIds['edu'], $this->storedModels($edu['id'])['seat-edu']);

        // And through the old API of the widget plugin.
        $body = $this->sendJson('POST', '/api.php?action=promptUpdate', ['topic' => 'seat-edu', 'aiModel' => $this->rowIds['pro']]);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus(), (string) json_encode($body));
        self::assertSame('model_not_in_plan', $body['code']);
        self::assertStringContainsString(self::REFUSAL, $body['error']);
        self::assertSame((string) $this->rowIds['edu'], $this->storedModels($edu['id'])['seat-edu']);
    }

    public function testAProAccountStoresTheProModelWithATaskPrompt(): void
    {
        $pro = $this->account('PRO');
        $this->authenticateClient($this->client, $pro['user']);

        $this->sendJson('POST', '/api/v1/prompts', $this->prompt('seat-pro', $this->rowIds['pro']));

        self::assertSame(Response::HTTP_CREATED, $this->httpStatus());
        self::assertSame(['seat-pro' => (string) $this->rowIds['pro']], $this->storedModels($pro['id']));
    }

    public function testWhileTheRuleIsOffAnEduAccountStoresAnyModelWithATaskPrompt(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        $edu = $this->account('EDU');
        $this->authenticateClient($this->client, $edu['user']);

        $created = $this->sendJson('POST', '/api/v1/prompts', $this->prompt('seat-pro', $this->rowIds['pro']));
        self::assertSame(Response::HTTP_CREATED, $this->httpStatus(), (string) json_encode($created));
        $this->sendJson('PUT', '/api/v1/prompts/'.(int) $created['prompt']['id'], ['metadata' => ['aiModel' => $this->rowIds['core']]]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame(['seat-pro' => (string) $this->rowIds['core']], $this->storedModels($edu['id']));

        $this->sendJson('POST', '/api.php?action=promptUpdate', ['topic' => 'seat-pro', 'aiModel' => $this->rowIds['pro']]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame(['seat-pro' => (string) $this->rowIds['pro']], $this->storedModels($edu['id']));
    }

    public function testApplyingTheRecommendedModelsAnswersWithTheModelsTheSeatGets(): void
    {
        // No setting names a starting model for CORE here, so its reset stores the recommended models.
        $core = $this->account('CORE');
        $this->authenticateClient($this->client, $core['user']);
        $policy = static::getContainer()->get(GroupPolicyService::class);
        // Every service of the installation is a frontier service, so the recommended chat model is above CORE, whichever it is.
        $services = $this->connection()->fetchFirstColumn("SELECT DISTINCT LOWER(BSERVICE) FROM BMODELS WHERE BTAG = 'chat'");
        $this->store(BillingSetting::FRONTIER_SERVICES, implode(',', $services));

        $body = $this->sendJson('POST', '/api/v1/config/models/defaults/reset', []);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) json_encode($body));
        self::assertArrayNotHasKey('plan', $body);
        $stored = $this->storedDefaults($core['id']);
        self::assertSame([], array_diff_key($body['defaults'], $stored), 'the answer names only capabilities the reset stored');
        foreach ($body['defaults'] as $capability => $modelId) {
            self::assertTrue($policy->seatReaches($core['id'], (int) $modelId, $capability), $capability.' answers with a model the seat reaches');
        }
        if (isset($stored['CHAT'])) {
            self::assertSame($this->rowIds['edu'], $body['defaults']['CHAT'] ?? null, 'chat names the default of the installation, which the seat reaches');
        }
        // What the page reads next is what the reset answered, for every capability the page shows.
        $read = $this->sendJson('GET', '/api/v1/config/models/defaults', []);
        self::assertNull($read['plan']);
        $shown = array_filter($read['defaults'], static fn (mixed $id): bool => null !== $id);
        self::assertSame($this->rowIds['edu'], $shown['CHAT'] ?? null);
        self::assertEquals(array_intersect_key($shown, $body['defaults']), array_intersect_key($body['defaults'], $shown));
    }

    public function testWhileTheRuleIsOffTheResetAnswersWithWhatItStored(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        $core = $this->account('CORE');
        $this->authenticateClient($this->client, $core['user']);

        $body = $this->sendJson('POST', '/api/v1/config/models/defaults/reset', []);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) json_encode($body));
        self::assertEquals($this->storedDefaults($core['id']), $body['defaults']);
        self::assertArrayNotHasKey('plan', $body);
    }

    public function testACallWithoutAModelIsStoppedForAnEduAccountWhenThePlanHoldsNoModel(): void
    {
        $edu = $this->account('EDU');
        $facade = static::getContainer()->get(AiFacade::class);
        $models = static::getContainer()->get(ModelConfigService::class);
        // The call of this test goes to the test provider, which answers inside the process.
        $this->connection()->executeStatement("INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (?, 'ai', 'default_chat_provider', 'test')", [$edu['id']]);
        self::assertSame('test', $models->getDefaultProvider($edu['id'], 'chat'));
        self::assertInstanceOf(TestProvider::class, static::getContainer()->get(ProviderRegistry::class)->getChatProvider('test'));
        $picked = (new TestProvider())->getDefaultModels()['chat'];
        // The model of EDU moves up to CORE: no model of the installation is in the plan of EDU any more.
        $this->assign('edu', 'CORE');
        static::getContainer()->get(SeatModelRules::class)->reset();

        try {
            $facade->chat('hi', $edu['id'], ['provider' => null, 'model' => null]);
            self::fail('The provider answered with the model it picks by itself.');
        } catch (AiCallRefusedException $stopped) {
            self::assertInstanceOf(NoModelInPlanException::class, $stopped->getPrevious());
            self::assertSame('No model of your plan is available on this installation right now.', $stopped->getMessage());
        }
        try {
            $facade->chatStream('hi', static function (): void {
            }, $edu['id'], ['provider' => null, 'model' => null]);
            self::fail('The provider streamed an answer with the model it picks by itself.');
        } catch (AiCallRefusedException $stopped) {
            self::assertInstanceOf(NoModelInPlanException::class, $stopped->getPrevious());
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM BUSELOG WHERE BUSERID = ?', [$edu['id']]), 'no usage row');

        // Once the plan of EDU holds the model the provider picks by itself, the same call runs on it.
        $this->store(BillingSetting::PLAN_MODELS, (string) json_encode(['test:'.$picked => 'EDU'], \JSON_UNESCAPED_SLASHES));
        static::getContainer()->get(SeatModelRules::class)->reset();
        $answer = $facade->chat('hi', $edu['id'], ['provider' => null, 'model' => null]);
        self::assertSame('test', $answer['provider']);
        self::assertSame($picked, $answer['model']);

        // While the rule is off the call runs whatever the plan holds, as before.
        $this->assign('edu', 'CORE');
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        static::getContainer()->get(SeatModelRules::class)->reset();
        $answer = $facade->chat('hi', $edu['id'], ['provider' => null, 'model' => null]);
        self::assertSame('test', $answer['provider']);
        self::assertSame($picked, $answer['model']);
    }

    public function testTheContainerAsksTheSeatAtTheNewPlaces(): void
    {
        $hooks = array_map(static fn (array $entry): string => $entry['hook']::class, static::getContainer()->get(AiFacade::class)->pipeline()->registeredHooks());
        self::assertContains(SeatModelHook::class, $hooks, 'the pipeline of the facade holds the stop');

        $aliases = static::getContainer()->get(AssistantAliasResolver::class);
        self::assertInstanceOf(ModelAllowListGuard::class, (new \ReflectionProperty(AssistantAliasResolver::class, 'plan'))->getValue($aliases), 'the list of assistant aliases asks the seat');
    }

    /**
     * @return array<string, mixed> the body that creates a task prompt with a model
     */
    private function prompt(string $topic, int $modelId): array
    {
        return ['topic' => $topic, 'shortDescription' => 'A seat rule prompt', 'prompt' => 'Answer briefly.', 'metadata' => ['aiModel' => $modelId]];
    }

    /**
     * @return array<string, string> topic → the model stored with the prompt of that topic
     */
    private function storedModels(int $userId): array
    {
        $rows = $this->connection()->fetchAllKeyValue(
            "SELECT p.BTOPIC, m.BMETAVALUE FROM BPROMPTS p JOIN BPROMPTMETA m ON m.BPROMPTID = p.BID AND m.BMETAKEY = 'aiModel' WHERE p.BOWNERID = ? ORDER BY p.BID",
            [$userId],
        );

        return array_map(static fn (mixed $value): string => (string) $value, $rows);
    }

    /**
     * @return array<string, int> capability → the default stored for the account
     */
    private function storedDefaults(int $userId): array
    {
        $rows = $this->connection()->fetchAllKeyValue("SELECT BSETTING, BVALUE FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL'", [$userId]);

        return array_map(static fn (mixed $value): int => (int) $value, $rows);
    }
}
