<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\AI\Service\AiFacade;
use App\AI\Service\AiVisionExecutor;
use App\Entity\Agent;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\Widget;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Agent\AssistantAliasResolver;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelRules;
use App\Service\Billing\SeatVisionCall;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Message\Chat\ChatModelSelector;
use App\Service\Message\FileAnalysis\AnalysisContext;
use App\Service\Message\FileAnalysis\AnalysisModel;
use App\Service\Message\FileAnalysis\AnalysisReply;
use App\Service\ModelConfigService;
use App\Service\Vision\VisionAttachmentEncoder;
use App\Service\Vision\VisionModelResolver;
use App\Service\Widget\WidgetSetupService;
use App\Service\Widget\WidgetSummaryService;
use App\Tests\Support\CatalogTags;
use App\Tests\Support\SeatRuleStack;
use App\Tests\Trait\AuthenticatedTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The seat rule at the places that take a model from somewhere else than
 * the default of the account: an id a request names, an id stored with an
 * object of the account, a row another object brings along. Each place is
 * driven through the real kernel, by its route where it has one.
 *
 * A place that saves a model refuses one the seat does not reach with 403
 * `model_not_in_plan` and stores nothing. A place that uses a stored or a
 * named model passes it over, and the step runs on the model the account
 * would get without it.
 *
 * Every model here is a row of the test provider, which answers inside
 * the process. A case that lets a step run first checks that the step
 * resolved to such a row, so no request can leave the process.
 */
final class SeatModelPlacesTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SeatRuleStack;

    private const REFUSAL = 'is not included in your plan';

    protected function setUp(): void
    {
        $this->switchTheSeatRuleOn();
        // Every default a step can fall to is a row of the test provider.
        foreach (['CHAT', 'ANALYZE', 'SORT'] as $capability) {
            $this->setGlobalDefault($capability, $this->rowIds['basic']);
        }
    }

    protected function tearDown(): void
    {
        $this->putEverythingBack();
        parent::tearDown();
    }

    public function testAWidgetSetupModelTheSeatDoesNotReachIsRefusedAndNothingIsStored(): void
    {
        $edu = $this->account('EDU');
        $widget = $this->widgetOf($edu['user']);
        $this->authenticateClient($this->client, $edu['user']);
        $path = '/api/v1/widgets/'.$widget->getWidgetId().'/setup/prompt';

        $body = $this->sendJson('PUT', $path, ['prompt' => 'Ask what the shop sells.', 'modelId' => $this->rowIds['frontier']]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['code']);
        self::assertStringContainsString(self::REFUSAL, $body['error']);
        self::assertStringContainsString($this->rowNames['frontier'], $body['error']);
        self::assertSame([], $this->storedPrompts($edu['id']), 'nothing is stored');

        // A model the seat reaches is stored as before.
        $this->sendJson('PUT', $path, ['prompt' => 'Ask what the shop sells.', 'modelId' => $this->rowIds['basic']]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame([(string) $this->rowIds['basic']], array_column($this->storedPrompts($edu['id']), 'BSHORTDESC'));
    }

    public function testAWidgetSummaryModelTheSeatDoesNotReachIsRefusedAndNothingIsStored(): void
    {
        $edu = $this->account('EDU');
        $widget = $this->widgetOf($edu['user']);
        $this->authenticateClient($this->client, $edu['user']);
        $path = '/api/v1/widgets/'.$widget->getWidgetId().'/summaries/prompt';

        $body = $this->sendJson('PUT', $path, ['prompt' => 'Summarise: {{CONVERSATIONS}}', 'modelId' => $this->rowIds['frontier']]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['code']);
        self::assertStringContainsString(self::REFUSAL, $body['error']);
        self::assertSame([], $this->storedPrompts($edu['id']), 'nothing is stored');

        $this->sendJson('PUT', $path, ['prompt' => 'Summarise: {{CONVERSATIONS}}', 'modelId' => $this->rowIds['regular']]);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus(), 'a regular model is above an EDU seat as well');

        $this->sendJson('PUT', $path, ['prompt' => 'Summarise: {{CONVERSATIONS}}']);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), 'a prompt without a model is stored as before');
        self::assertSame([''], array_column($this->storedPrompts($edu['id']), 'BSHORTDESC'));
    }

    public function testAPlanWithoutALimitStoresAnyModelForBothSteps(): void
    {
        $pro = $this->account('PRO');
        $widget = $this->widgetOf($pro['user']);
        $this->authenticateClient($this->client, $pro['user']);

        foreach (['/setup/prompt', '/summaries/prompt'] as $step) {
            $this->sendJson('PUT', '/api/v1/widgets/'.$widget->getWidgetId().$step, ['prompt' => 'Use the best model.', 'modelId' => $this->rowIds['frontier']]);
            self::assertSame(Response::HTTP_OK, $this->httpStatus(), $step);
        }

        self::assertSame([(string) $this->rowIds['frontier'], (string) $this->rowIds['frontier']], array_column($this->storedPrompts($pro['id']), 'BSHORTDESC'));
    }

    public function testWhileTheRuleIsOffAnEduAccountStoresAnyModelForBothSteps(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        $edu = $this->account('EDU');
        $widget = $this->widgetOf($edu['user']);
        $this->authenticateClient($this->client, $edu['user']);

        foreach (['/setup/prompt', '/summaries/prompt'] as $step) {
            $this->sendJson('PUT', '/api/v1/widgets/'.$widget->getWidgetId().$step, ['prompt' => 'Use the best model.', 'modelId' => $this->rowIds['frontier']]);
            self::assertSame(Response::HTTP_OK, $this->httpStatus(), $step);
        }

        $setup = static::getContainer()->get(WidgetSetupService::class);
        self::assertSame($this->rowIds['frontier'], $this->setupModel($setup, $edu['id'], $this->rowIds['frontier'])['model_id'], 'and the step runs on it');
    }

    public function testASetupModelStoredBeforeThePlanChangedIsNotUsedByTheInterview(): void
    {
        // The account stored the model while its plan reached it.
        $account = $this->account('PRO');
        $widget = $this->widgetOf($account['user']);
        $this->authenticateClient($this->client, $account['user']);
        $this->sendJson('PUT', '/api/v1/widgets/'.$widget->getWidgetId().'/setup/prompt', ['prompt' => 'Answer in one sentence.', 'modelId' => $this->rowIds['frontier']]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());

        $this->moveTo($account['id'], 'EDU');

        // The step must resolve to a row of the test provider before it is allowed to run.
        $resolved = $this->setupModel(static::getContainer()->get(WidgetSetupService::class), $account['id'], $this->rowIds['frontier']);
        self::assertSame(['provider' => 'test', 'model' => $this->rowNames['basic'], 'model_id' => $this->rowIds['basic']], $resolved);

        $this->sendJson('POST', '/api/v1/widgets/'.$widget->getWidgetId().'/setup-chat', ['text' => 'hello']);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        $used = array_column($this->connection()->fetchAllAssociative('SELECT BMODEL FROM BUSELOG WHERE BUSERID = ?', [$account['id']]), 'BMODEL');
        self::assertNotContains($this->rowNames['frontier'], $used, 'no usage on the model the seat does not reach');
        self::assertContains($this->rowNames['basic'], $used, 'the interview ran on the model of the seat');
    }

    public function testASummaryModelStoredBeforeThePlanChangedIsNotUsed(): void
    {
        $account = $this->account('PRO');
        $widget = $this->widgetOf($account['user']);
        $this->authenticateClient($this->client, $account['user']);
        $this->sendJson('PUT', '/api/v1/widgets/'.$widget->getWidgetId().'/summaries/prompt', ['prompt' => 'Summarise: {{CONVERSATIONS}}', 'modelId' => $this->rowIds['frontier']]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());

        self::assertSame($this->rowIds['frontier'], $this->summaryModel($widget), 'the plan reaches the stored model');

        $this->moveTo($account['id'], 'EDU');

        self::assertSame($this->rowIds['basic'], $this->summaryModel($widget), 'the summary runs on the model the seat would get');
    }

    /** @return iterable<string, array{string}> */
    public static function tagsWithoutAClass(): iterable
    {
        foreach (CatalogTags::ofTheCatalogWithoutAClass() as $tag) {
            yield $tag => [$tag];
        }
    }

    #[DataProvider('tagsWithoutAClass')]
    public function testARowOfAnotherTagNamedInAChatTurnIsNotUsedAndWorksForWhatItIs(string $tag): void
    {
        // Priced like a frontier model, as a memory or an embedding model can be.
        $this->addRow('other', $tag, 25.0);
        $this->em()->clear();
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $selector = $this->chatModelSelector();
        $policy = static::getContainer()->get(GroupPolicyService::class);
        $other = $this->rowIds['other'];
        $own = CatalogTags::ownCapability($tag);

        // Named in a chat turn: "Again" with the row, and a row a widget names.
        self::assertSame($this->rowIds['basic'], $selector->forStreamedTurn($this->turn($edu['id'], ['model_id' => $other]))->modelId, 'the streamed turn');
        self::assertSame($this->rowIds['basic'], $selector->forBufferedTurn($this->turn($edu['id'], ['model_id' => $other]))->modelId, 'the buffered turn');
        self::assertSame($this->rowIds['basic'], $selector->forStreamedTurn($this->turn($edu['id'], ['override_model_id' => $other]))->modelId, 'a row a widget names');
        self::assertFalse($policy->isModelAllowed($edu['id'], $other, 'CHAT'));
        self::assertFalse($policy->seatReaches($edu['id'], $other, 'PIC2TEXT'));

        // Used for what it is.
        self::assertTrue($policy->isModelAllowed($edu['id'], $other, $own), 'asked for as '.$own);
        self::assertTrue($policy->seatReaches($edu['id'], $other, $own));
        self::assertContains($other, array_column($policy->filterModelsByAllowList($edu['id'], [['id' => $other, 'service' => 'test', 'providerId' => $this->rowNames['other'], 'tag' => $tag]], $own), 'id'), 'listed in its own picker');
        self::assertSame([], $policy->filterModelsByAllowList($edu['id'], [['id' => $other, 'service' => 'test', 'providerId' => $this->rowNames['other'], 'tag' => $tag]], 'CHAT'), 'and in no chat picker');

        // A plan without a limit, and every plan while the rule is off, is not asked.
        self::assertTrue($policy->isModelAllowed($pro['id'], $other, 'CHAT'));
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        static::getContainer()->get(SeatModelRules::class)->reset();
        self::assertTrue($policy->isModelAllowed($edu['id'], $other, 'CHAT'));
    }

    public function testThePickerOfAnEduAccountOffersARowOfAnotherTagOnlyForWhatItIs(): void
    {
        // A tag only an admin gives a row: the page offers such a row in every picker.
        $this->addRow('by-hand', 'analyze', 0.1);
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');

        $ofEdu = $this->pickers($edu['user']);
        $ofPro = $this->pickers($pro['user']);

        foreach (['CHAT', 'SORT', 'ANALYZE', 'PIC2TEXT'] as $picker) {
            self::assertNotContains($this->rowIds['by-hand'], $ofEdu[$picker], $picker.': a step that asks for a chat or a vision model');
            self::assertContains($this->rowIds['by-hand'], $ofPro[$picker], $picker.': a plan without a limit');
        }
        foreach (['TEXT2PIC', 'MEM', 'SOUND2TEXT'] as $picker) {
            self::assertContains($this->rowIds['by-hand'], $ofEdu[$picker], $picker.': as before');
        }
        self::assertContains($this->rowIds['basic'], $ofEdu['CHAT']);
        self::assertNotContains($this->rowIds['frontier'], $ofEdu['CHAT']);
    }

    public function testTheMemoryStepOfAnEduAccountKeepsItsModel(): void
    {
        $this->addRow('memory', 'mem', 25.0);
        $this->setGlobalDefault('MEM', $this->rowIds['memory']);
        $edu = $this->account('EDU');

        self::assertSame($this->rowIds['memory'], static::getContainer()->get(ModelConfigService::class)->getDefaultModel('MEM', $edu['id']), 'no step ends without a model because of the seat rule');
    }

    public function testAStartingModelWithAColonInItsProviderIdIsFoundByEitherSpelling(): void
    {
        $edu = $this->account('EDU');
        $providerId = 'seat-co:lon-'.bin2hex(random_bytes(3));
        $this->addRow('colon', 'chat', 0.9, providerId: $providerId);
        $models = static::getContainer()->get(ModelConfigService::class);

        foreach (['test:'.$providerId, 'test:'.$providerId.':chat', 'test:'.str_replace(':', '-', $providerId), 'test:'.str_replace(':', '-', $providerId).':chat'] as $key) {
            $this->store(BillingSetting::SEAT_DEFAULT_CHAT, (string) json_encode(['EDU' => $key]));
            static::getContainer()->get(SeatModelRules::class)->reset();
            $this->em()->clear();

            self::assertSame($this->rowIds['colon'], $models->getDefaultModel('CHAT', $edu['id']), $key);
        }
    }

    public function testAnOverrideForAProviderIdWithAColonCountsInEitherSpelling(): void
    {
        $edu = $this->account('EDU');
        $providerId = 'seat-co:lon-'.bin2hex(random_bytes(3));
        $this->addRow('colon', 'chat', 25.0, providerId: $providerId);
        $policy = static::getContainer()->get(GroupPolicyService::class);

        self::assertFalse($policy->isModelAllowed($edu['id'], $this->rowIds['colon'], 'CHAT'), 'frontier by its price');
        foreach (['test:'.$providerId, 'test:'.str_replace(':', '-', $providerId).':chat'] as $key) {
            $this->store(BillingSetting::MODEL_CLASS_OVERRIDES, (string) json_encode([$key => 'basic']));
            static::getContainer()->get(SeatModelRules::class)->reset();

            self::assertTrue($policy->isModelAllowed($edu['id'], $this->rowIds['colon'], 'CHAT'), $key);
        }
    }

    public function testAPinnedSwitchThatCannotBeReadSwitchesTheRuleOff(): void
    {
        $edu = $this->account('EDU');
        self::assertNotContains($this->rowNames['frontier'], $this->listedModels($edu['key']));

        // Stored as on, pinned to a word that is no boolean.
        $this->pin(BillingSetting::SEAT_MODEL_RULES, 'maybe');

        self::assertContains($this->rowNames['frontier'], $this->listedModels($edu['key']), 'nobody is refused a model under a switch nobody can read');
    }

    public function testAnAssistantNamedAsTheModelIsRefusedWhenItsChatModelIsAboveTheSeatOfTheCaller(): void
    {
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        // One kernel for the requests below, so the assistant set here stays in place.
        $this->client->disableReboot();
        // An assistant without an id has no profile to look up: only its chat model counts here.
        $assistant = ['agent' => $this->createStub(Agent::class), 'instruction' => '', 'chatModel' => $this->row('frontier')];
        $aliases = $this->createStub(AssistantAliasResolver::class);
        $aliases->method('isAlias')->willReturnCallback(static fn (?string $model): bool => 'assistant:helper' === $model);
        $aliases->method('resolveAlias')->willReturn($assistant);
        static::getContainer()->set(AssistantAliasResolver::class, $aliases);
        $payload = ['model' => 'assistant:helper', 'messages' => [['role' => 'user', 'content' => 'hi']]];

        $body = $this->sendJson('POST', '/v1/chat/completions', $payload, ['HTTP_AUTHORIZATION' => 'Bearer '.$edu['key']]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_in_plan', $body['error']['code']);
        self::assertSame('The model `assistant:helper` is not included in your plan. It is available on PRO.', $body['error']['message']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM BUSELOG WHERE BUSERID = ?', [$edu['id']]), 'nothing ran');

        // A plan that reaches the model runs the assistant, on the test provider.
        $body = $this->sendJson('POST', '/v1/chat/completions', $payload, ['HTTP_AUTHORIZATION' => 'Bearer '.$pro['key']]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) json_encode($body));
        self::assertSame($this->rowNames['frontier'], $body['model']);
    }

    public function testAFileAnalysisThatNamesAModelAboveTheSeatAnswersWithTheDefault(): void
    {
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $models = static::getContainer()->get(ModelConfigService::class);
        $seat = static::getContainer()->get(GroupPolicyService::class);
        $choose = fn (int $userId, array $classification): ?int => AnalysisModel::choose(
            $models,
            $seat,
            AnalysisContext::for((new Message())->setUserId($userId)->setText('What does this file say?'), $classification, null, AnalysisReply::buffered()),
            'ANALYZE',
            'CHAT',
        )->id;

        self::assertSame($this->rowIds['basic'], $choose($edu['id'], ['model_id' => $this->rowIds['frontier']]), 'the model picked for Again');
        self::assertSame($this->rowIds['basic'], $choose($edu['id'], ['prompt_metadata' => ['aiModel' => $this->rowIds['regular']]]), 'the model of a task prompt');
        self::assertSame($this->rowIds['frontier'], $choose($pro['id'], ['model_id' => $this->rowIds['frontier']]), 'a plan that reaches it keeps it');

        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        static::getContainer()->get(SeatModelRules::class)->reset();
        self::assertSame($this->rowIds['frontier'], $choose($edu['id'], ['model_id' => $this->rowIds['frontier']]), 'as before while the rule is off');
    }

    public function testTheLastResortForAPictureIsAVisionModelTheSeatReaches(): void
    {
        // The two best vision chat rows of the catalog, the dearer one first.
        $this->addRow('vision-frontier', 'chat', 25.0, ['features' => ['vision']], quality: 9999.0);
        $this->addRow('vision-basic', 'chat', 0.5, ['features' => ['vision']], quality: 9998.0);
        // The picture default of the installation is a row that cannot read a picture, so the last resort answers.
        $this->setGlobalDefault('PIC2TEXT', $this->rowIds['basic']);
        $edu = $this->account('EDU');
        $pro = $this->account('PRO');
        $resolver = static::getContainer()->get(VisionModelResolver::class);

        self::assertSame($this->rowIds['vision-basic'], $resolver->resolve($edu['id'])?->getId(), 'the first vision row the seat reaches');
        self::assertSame($this->rowIds['vision-frontier'], $resolver->resolve($pro['id'])?->getId());

        // The seat reaches no vision row at all: none.
        $this->store(BillingSetting::BASIC_MAX_OUT_USD, '0.000001');
        $this->store(BillingSetting::MODEL_CLASS_OVERRIDES, '{}');
        static::getContainer()->get(SeatModelRules::class)->reset();
        $reached = $resolver->resolve($edu['id']);
        self::assertTrue(null === $reached || static::getContainer()->get(GroupPolicyService::class)->seatReaches($edu['id'], (int) $reached->getId(), 'PIC2TEXT'));
        self::assertNotSame($this->rowIds['vision-frontier'], $reached?->getId());
        self::assertNotSame($this->rowIds['vision-basic'], $reached?->getId());

        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        static::getContainer()->get(SeatModelRules::class)->reset();
        self::assertSame($this->rowIds['vision-frontier'], $resolver->resolve($edu['id'])?->getId(), 'as before while the rule is off');
    }

    public function testThePictureAnalysisOfTheContainerAsksTheSeat(): void
    {
        $facade = static::getContainer()->get(AiFacade::class);

        $executor = (new \ReflectionProperty(AiFacade::class, 'vision'))->getValue($facade);

        self::assertInstanceOf(AiVisionExecutor::class, $executor, 'the facade got the executor of the container');
        self::assertInstanceOf(SeatVisionCall::class, (new \ReflectionProperty(AiVisionExecutor::class, 'seat'))->getValue($executor));
        self::assertSame($facade->pipeline(), (new \ReflectionProperty(AiVisionExecutor::class, 'pipeline'))->getValue($executor), 'on the pipeline every other call of the facade runs through');
        self::assertNotNull((new \ReflectionProperty(AiVisionExecutor::class, 'usageMeter'))->getValue($executor), 'and metered as before');
    }

    public function testADefaultTheSeatDoesNotReachIsRefusedOnSaveWhateverElseIsSwitchedOn(): void
    {
        $edu = $this->account('EDU');
        $this->authenticateClient($this->client, $edu['user']);
        $config = static::getContainer()->get(ConfigRepository::class);

        foreach (['1', '0'] as $groupPolicies) {
            $config->setValue($edu['id'], 'IAM', 'GROUP_POLICIES_ENABLED', $groupPolicies);

            $body = $this->sendJson('POST', '/api/v1/config/models/defaults', ['defaults' => ['CHAT' => $this->rowIds['frontier']]]);

            self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus(), 'group policies '.$groupPolicies);
            self::assertSame('model_not_in_plan', $body['code']);
            self::assertStringContainsString(self::REFUSAL, $body['error']);
            self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL'", [$edu['id']]), 'nothing is stored');
        }

        $body = $this->sendJson('POST', '/api/v1/config/models/defaults', ['defaults' => ['CHAT' => $this->rowIds['basic']]]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) json_encode($body));
        self::assertSame((string) $this->rowIds['basic'], (string) $this->connection()->fetchOne("SELECT BVALUE FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL' AND BSETTING = 'CHAT'", [$edu['id']]));
    }

    public function testAPlannerModelTheSeatDoesNotReachIsRefusedOnSave(): void
    {
        $edu = $this->account('EDU');
        $this->authenticateClient($this->client, $edu['user']);

        foreach (['modelId', 'readingModelId', 'checkingModelId'] as $slot) {
            $body = $this->sendJson('POST', '/api/v1/config/routing/planner-model', [$slot => $this->rowIds['frontier']]);

            self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus(), $slot);
            self::assertSame('model_not_in_plan', $body['code']);
        }
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL'", [$edu['id']]), 'nothing is stored');

        // A model the seat reaches is accepted; the planner is an instance setting now (§0 #20), so nothing is stored.
        $this->sendJson('POST', '/api/v1/config/routing/planner-model', ['modelId' => $this->rowIds['basic']]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL'", [$edu['id']]));
    }

    public function testWhileTheRuleIsOffAnEduAccountSavesAnyDefault(): void
    {
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        $edu = $this->account('EDU');
        $this->authenticateClient($this->client, $edu['user']);

        $this->sendJson('POST', '/api/v1/config/models/defaults', ['defaults' => ['CHAT' => $this->rowIds['frontier']]]);
        $answers = ['defaults' => $this->httpStatus()];
        $this->sendJson('POST', '/api/v1/config/routing/planner-model', ['modelId' => $this->rowIds['frontier']]);
        $answers['planner'] = $this->httpStatus();

        self::assertSame(['defaults' => Response::HTTP_OK, 'planner' => Response::HTTP_OK], $answers);
    }

    public function testTheDefaultsAnswerMarksTheModelOfTheSeatAsLockedOnlyUnderAnAdminsLock(): void
    {
        $this->setGlobalDefault('CHAT', $this->rowIds['frontier']);
        $edu = $this->account('EDU');
        $this->authenticateClient($this->client, $edu['user']);
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue($edu['id'], 'IAM', 'GROUPS_ENABLED', '1');
        $config->setValue($edu['id'], 'IAM', 'GROUP_POLICIES_ENABLED', '1');

        $this->client->request('GET', '/api/v1/config/models/defaults');
        $body = (array) json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame($this->rowIds['basic'], $body['defaults']['CHAT'], 'the model of the seat');
        self::assertFalse($body['locked']['CHAT'], 'nobody locked it: the person may choose another model their seat reaches');

        // An admin locks the default of the installation. The person cannot store one of their own.
        $this->setGlobalDefault('CHAT', $this->rowIds['frontier'], locked: true);
        $this->client->request('GET', '/api/v1/config/models/defaults');
        $body = (array) json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame($this->rowIds['basic'], $body['defaults']['CHAT'], 'the seat still decides which model answers');
        self::assertTrue($body['locked']['CHAT'], 'the lock of the admin: the choice is closed');
        $this->sendJson('POST', '/api/v1/config/models/defaults', ['defaults' => ['CHAT' => $this->rowIds['basic']]]);
        self::assertSame(Response::HTTP_CONFLICT, $this->httpStatus(), 'and a save is refused as locked');
    }

    public function testThePlansAnswerSaysWhichPlanIsASeat(): void
    {
        $this->client->request('GET', '/api/v1/subscription/plans');
        $body = (array) json_decode((string) $this->client->getResponse()->getContent(), true);
        $seats = [];
        foreach ($body['plans'] as $plan) {
            self::assertIsBool($plan['seat'], $plan['id']);
            $seats[$plan['id']] = $plan['seat'];
        }

        self::assertNotSame([], $seats);
        foreach ($seats as $plan => $isSeat) {
            self::assertSame(in_array($plan, ['EDU', 'CORE', 'PRO'], true), $isSeat, $plan);
        }
    }

    /**
     * @return array<string, list<int>> picker → the ids of the rows `GET /api/v1/config/models` offers the account in it
     */
    private function pickers(User $user): array
    {
        $this->authenticateClient($this->client, $user);
        $this->client->request('GET', '/api/v1/config/models');
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        $body = (array) json_decode((string) $this->client->getResponse()->getContent(), true);

        return array_map(static fn (array $rows): array => array_column($rows, 'id'), $body['models']);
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
     * The model the setup interview would run on, without running it.
     *
     * @return array{provider: string, model: string, model_id: int}
     */
    private function setupModel(WidgetSetupService $service, int $ownerId, ?int $storedModelId): array
    {
        $owner = $this->em()->find(User::class, $ownerId);

        return (new \ReflectionMethod($service, 'resolveAiModelConfig'))->invoke($service, $owner, $storedModelId);
    }

    /** The id of the model the chat summary of a widget would run on, without running it. */
    private function summaryModel(Widget $widget): int
    {
        $service = static::getContainer()->get(WidgetSummaryService::class);
        $now = $this->em()->find(Widget::class, $widget->getId());
        self::assertInstanceOf(Widget::class, $now);
        $stored = (new \ReflectionMethod($service, 'resolveSummaryConfig'))->invoke($service, $now, 'visitor: hi', 'system')['modelId'];

        return (new \ReflectionMethod($service, 'resolveAiModelConfig'))->invoke($service, $now->getOwnerId(), $stored)['model_id'];
    }

    /**
     * @return list<array<string, mixed>> the prompts stored for an account
     */
    private function storedPrompts(int $userId): array
    {
        return $this->connection()->fetchAllAssociative('SELECT BTOPIC, BSHORTDESC FROM BPROMPTS WHERE BOWNERID = ? ORDER BY BID', [$userId]);
    }
}
