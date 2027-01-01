<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Tests\Architecture\Support\ModelTakers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A place that takes a model asks whether the seat of the account reaches
 * it, or this test says in one sentence why it does not decide access.
 *
 * {@see SeatModelCallersTest} lists who asks. This is the other half: a
 * place that takes a model and asks nobody. {@see ModelTakers} knows such
 * a place by its source text: a model id read from a request or from a
 * stored object of an account, a row looked up to be used, the rows of a
 * tag, the model a provider names by itself, the provider of a model id,
 * a stored default.
 *
 * Every place the scan finds is in {@see TAKERS}, by file and family,
 * with how often the file does it. The answer of a row is either the
 * question the file asks, written `Class::method`, which the scan then
 * looks for in the file, or the sentence. So a new place changes a number
 * or adds a row, fails here, and is read in review: does it ask? A file
 * that stores a default for an account asks the seat by itself
 * ({@see SEAT_ALONE}), so the answer does not depend on any other switch.
 *
 * The rule itself has to know what a model is asked for: a row of a tag
 * without a plan is reached for its own purpose and not for a chat step. A
 * question that leaves the capability out is listed in
 * {@see ASK_WITHOUT_A_CAPABILITY} with the reason that it may.
 *
 * What a pattern matches is shown on sample text in {@see places()}: the
 * lines as they stood before the seat was asked there, and as they stand
 * now.
 */
final class SeatModelTakersTest extends TestCase
{
    private const EMBEDDING = 'An embedding model: a purpose without a plan, limited by the usage budget.';
    private const SPEECH = 'A speech model: a purpose without a plan, limited by the usage budget.';
    private const INSTALLATION = 'An admin sets this model for the whole installation; no account names it.';
    private const REPORTS = 'Names the model that answered in a reply, a usage record or a log line; it picks none.';
    private const SEARCH_VECTOR = 'Reads the embedding model a search vector was made with; embedding has no plan.';
    private const PRICE = 'Looks up the row of a model that has answered, for its price.';
    private const TURN_ASKS = 'Carries the model a turn names; ChatModelSelector asks before the turn uses it.';
    private const RERANK = 'The reranking model of the installation: no account names it, and a reranking row has no plan.';
    private const VOICE = 'A live voice session runs on a row tagged voice2voice only; a voice row has no plan.';

    /**
     * The questions a place may ask, by the class that answers. The first
     * two classes give the answer. The others ask one of them for their
     * caller ({@see testAClassThatAsksForItsCallerAsksItself()}).
     *
     * @var array<string, list<string>>
     */
    private const QUESTIONS = [
        'GroupPolicyService' => ['isModelAllowed', 'filterModelsByAllowList', 'seatReaches'],
        'ModelAllowListGuard' => ['assertAllowed', 'assertInPlan', 'assertIdInPlan', 'filterAllowed'],
        // The default of an account is a model it was asked about.
        'ModelConfigService' => ['getDefaultModel', 'getConfiguredDefaultModel', 'resolveUsableModelId'],
        'MediaModelGate' => ['assertUsable'],
        'OpenAiGatewayModels' => ['resolve', 'ofAssistant'],
        'SeatVisionCall' => ['refusal'],
        'WidgetStepModel' => ['resolve', 'reaches', 'storable'],
        'WidgetSetupService' => ['storableModelId'],
    ];

    /**
     * The questions that ask the seat rule alone, whatever else is
     * switched on. A place that stores a default for an account asks one
     * of these.
     *
     * @var list<string>
     */
    private const SEAT_ALONE = [
        'GroupPolicyService::seatReaches',
        'ModelAllowListGuard::assertInPlan',
        'ModelAllowListGuard::assertIdInPlan',
        'OpenAiGatewayModels::ofAssistant',
        'SeatVisionCall::refusal',
        'WidgetStepModel::reaches',
        'WidgetStepModel::storable',
        'WidgetSetupService::storableModelId',
    ];

    /**
     * Every place under `src/` that takes a model: `file#family` => how
     * often, and the question it asks or the sentence why it does not
     * decide access.
     *
     * @var array<string, array{int, string}>
     */
    private const TAKERS = [
        'AI/Credential/ProviderDefaultsService.php#row' => [1, self::INSTALLATION],
        'AI/Credential/ProviderDefaultsService.php#stores' => [1, self::INSTALLATION],
        'AI/Health/ModelAlternatives.php#list' => [1, 'GroupPolicyService::isModelAllowed'],
        'AI/Messages/MessagesModelResolver.php#list' => [1, 'ModelAllowListGuard::filterAllowed'],
        'AI/Messages/MessagesModelResolver.php#row' => [1, 'ModelAllowListGuard::assertAllowed'],
        'AI/Provider/AbstractChatCompletionsCloudProvider.php#builtin' => [1, 'The model a provider reads a picture with when the call names none; AiVisionExecutor asks the seat about it before the call.'],
        'AI/Service/AiEmbeddingExecutor.php#builtin' => [4, self::EMBEDDING],
        'AI/Service/AiFacade.php#builtin' => [3, 'Names the model a provider answers with when a call names none, for the reply and the usage record; SeatModelHook asks the seat about it before a chat call.'],
        'AI/Service/AiFacade.php#provider' => [3, self::SPEECH],
        'AI/Service/AiVisionExecutor.php#builtin' => [2, 'SeatVisionCall::refusal'],
        'Bundle/Section/PromptBundleSection.php#named' => [1, 'Writes the model of a prompt into an export as a catalog key; the chat turn asks when the prompt is used.'],
        'Bundle/Section/PromptBundleSection.php#row' => [1, 'Reads the model of a prompt back from an import by its catalog key; the chat turn asks when the prompt is used.'],
        'Command/ResearchLeadConformanceCommand.php#row' => [1, 'A console command an operator runs against a model they name; it serves no account.'],
        'Controller/AdminSearchConfigController.php#named' => [1, self::INSTALLATION],
        'Controller/ConfigController.php#named' => [1, self::INSTALLATION],
        'Controller/LegacyApiController.php#named' => [2, 'Reads the model of a prompt from the request; PromptModelEligibilityValidator asks before it is stored.'],
        'Controller/MediaController.php#named' => [4, 'Hands the named model to MediaGenerationService, which asks MediaModelGate.'],
        'Controller/MessageController.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Controller/OpenAICompatibleController.php#named' => [2, 'OpenAiGatewayModels::ofAssistant'],
        'Controller/WidgetController.php#named' => [1, 'WidgetSetupService::storableModelId'],
        'Controller/WidgetSummaryController.php#named' => [1, 'WidgetStepModel::storable'],
        'Module/Sidecar/LiveVoiceModule.php#list' => [1, 'Tells whether a live voice model is set up; it picks none for an account.'],
        'Plug/Rerank/Adapter/HttpRerankAdapter.php#list' => [1, self::RERANK],
        'Plug/Rerank/Adapter/HttpRerankAdapter.php#row' => [1, self::RERANK],
        'Plug/Rerank/RerankAdminService.php#list' => [1, self::INSTALLATION],
        'Plug/Rerank/RerankAdminService.php#stores' => [1, self::INSTALLATION],
        'Repository/ModelHealthRepository.php#named' => [1, 'Reads the ids of health records from a query result.'],
        'Repository/ModelRepository.php#list' => [2, 'Defines the lookups; these calls are parts of them.'],
        'Repository/ModelRepository.php#row' => [2, 'Defines the lookups; these calls are parts of them.'],
        'Service/Admin/DefaultModelMover.php#row' => [2, 'Finds the stored defaults that name a model being removed; each replacement passes isModelAllowed() or isModelAllowedForGroup().'],
        'Service/Admin/ModelImportService.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Agent/AgentRuntimeResolver.php#row' => [1, 'Translates the model keys of an agent into ids; ChatModelSelector asks before the turn uses one.'],
        'Service/Agent/AssistantAliasResolver.php#row' => [1, 'ModelAllowListGuard::assertInPlan'],
        'Service/Agent/Describe/AgentDescriptionReader.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/AgentTemplate/AgentTemplateModelBinder.php#row' => [1, 'Translates between the id and the catalog key of a model for an agent template; the chat turn asks when the agent runs.'],
        'Service/AgentTemplate/AgentTemplateRequirementChecker.php#list' => [1, 'Tells whether the installation has an active model of a tag; it picks none.'],
        'Service/Api/OpenAiGatewayModels.php#row' => [1, 'ModelAllowListGuard::assertAllowed'],
        'Service/Api/OpenAiModelList.php#list' => [1, 'ModelAllowListGuard::filterAllowed'],
        'Service/Billing/PlanFrontierModels.php#list' => [1, 'Lists the chat models of the frontier services that each plan includes, for the plans answer; it picks no model for an account.'],
        'Service/Billing/SeatDefaultModel.php#list' => [2, 'Is handed the answer: GroupPolicyService passes isModelAllowed() in, and every candidate goes through it.'],
        'Service/Billing/SeatDefaultModel.php#row' => [2, 'Is handed the answer: GroupPolicyService passes isModelAllowed() in, and every candidate goes through it.'],
        'Service/Chat/Loop/ChatLoopGate.php#named' => [1, 'Decides only whether the tool loop runs for the model of a turn; ChatModelSelector asks before the turn uses it.'],
        'Service/Chat/Loop/ChatLoopModels.php#row' => [1, 'Looks up the row of the model of a turn to see whether it calls tools; ChatModelSelector asked before.'],
        'Service/Chat/Loop/ChatRunEditorModel.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Chat/Run/ChatTurnJob.php#named' => [4, self::TURN_ASKS],
        'Service/Chat/Stream/StreamFailureReporter.php#provider' => [1, self::REPORTS],
        'Service/Chat/Stream/StreamMessageMeta.php#named' => [1, self::REPORTS],
        'Service/Chat/Stream/StreamModelRouting.php#named' => [5, 'Names the model a turn is announced with, and hands a continuation the model of the answer it continues; ChatModelSelector picks the model that answers, and asks.'],
        'Service/Chat/Stream/StreamModelRouting.php#provider' => [1, 'Names the model a turn is announced with; ChatModelSelector picks the model that answers, and asks.'],
        'Service/Chat/Stream/VoiceReplyStep.php#named' => [1, self::REPORTS],
        'Service/Context/ContextCondenser.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Desktop/DesktopGeneratedMediaService.php#row' => [1, 'ModelAllowListGuard::assertAllowed'],
        'Service/Email/InboundEmailHandlerService.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Email/Turn/EmailVoiceReply.php#provider' => [1, self::SPEECH],
        'Service/Embedding/EmbeddingCostEstimator.php#provider' => [1, self::EMBEDDING],
        'Service/Embedding/EmbeddingMetadataService.php#provider' => [1, self::EMBEDDING],
        'Service/Embedding/EmbeddingModelSwitch.php#provider' => [1, self::INSTALLATION],
        'Service/Embedding/VectorizeBindingService.php#stores' => [1, self::INSTALLATION],
        'Service/File/FileGroupSorter.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/File/Index/IndexRun.php#named' => [1, 'The request that started the run chose the model; the run only carries its number to the next step.'],
        'Service/File/ProcessModelHints.php#row' => [1, 'Takes the embedding model an upload names, a purpose without a plan; the analysis key is checked and not used.'],
        'Service/Guard/PromptInjectionGuard.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Iam/Policy/GroupPolicyService.php#row' => [5, 'GroupPolicyService::isModelAllowed'],
        'Service/Media/MediaGenerationService.php#named' => [4, 'MediaModelGate::assertUsable'],
        'Service/Media/MediaJob.php#named' => [2, 'Reads a media job back from its stored form; MediaGenerationService asked before the job was made.'],
        'Service/Media/MediaJobService.php#named' => [2, 'Writes the model MediaGenerationService asked about into the job.'],
        'Service/Memory/MemoryEmbeddingModelResolver.php#provider' => [1, self::EMBEDDING],
        'Service/Message/AgainHandler.php#named' => [1, self::TURN_ASKS],
        'Service/Message/Chat/ChatModelSelector.php#named' => [9, 'ModelConfigService::resolveUsableModelId'],
        'Service/Message/Chat/ChatModelSelector.php#provider' => [2, 'ModelConfigService::resolveUsableModelId'],
        'Service/Message/FileAnalysis/AnalysisContext.php#named' => [1, 'Reads the model of the task prompt; AnalysisModel::choose() asks before it is used.'],
        'Service/Message/FileAnalysis/AnalysisModel.php#named' => [2, 'GroupPolicyService::seatReaches'],
        'Service/Message/FileAnalysis/AnalysisModel.php#provider' => [1, 'GroupPolicyService::seatReaches'],
        'Service/Message/Handler/Media/MediaModelResolver.php#named' => [7, 'GroupPolicyService::seatReaches'],
        'Service/Message/InputEnhancer.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Message/MediaPromptExtractor.php#named' => [1, 'Removes the key from the options of a turn; it reads no model.'],
        'Service/Message/MessageApiFormatter.php#named' => [1, self::REPORTS],
        'Service/Message/MessageSorter.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Message/Processing/TurnClassificationResolver.php#named' => [5, self::TURN_ASKS],
        'Service/Message/Processing/TurnClassificationResolver.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Message/Processing/TurnDispatcher.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Message/Routing/EmbeddingRouterService.php#provider' => [1, self::EMBEDDING],
        'Service/Message/SearchQueryGenerator.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/MessagesGateway/ApiSessionSummaryService.php#provider' => [1, 'The model of a coding session sums that session up; OpenAiGatewayModels asked before it answered the request.'],
        'Service/Model/ModelDefaultsService.php#stores' => [1, 'ModelAllowListGuard::assertIdInPlan'],
        'Service/Model/PromptModelEligibilityValidator.php#named' => [2, 'ModelAllowListGuard::assertIdInPlan'],
        'Service/Model/RoutingModelsService.php#stores' => [1, 'Stores the summary model an admin sets for the whole instance. No member names it.'],
        'Service/ModelConfigService.php#list' => [2, 'GroupPolicyService::isModelAllowed'],
        'Service/ModelConfigService.php#provider' => [5, 'GroupPolicyService::isModelAllowed'],
        'Service/ModelConfigService.php#row' => [4, 'GroupPolicyService::isModelAllowed'],
        'Service/ModelConfigService.php#stores' => [1, 'Writes the recommended defaults of the catalogue for a person who resets theirs. The person names none of them, and getDefaultModel() asks when one is used.'],
        'Service/Multitask/Execution/Recovery/RecoveryModelCall.php#provider' => [1, 'ModelConfigService::getConfiguredDefaultModel'],
        'Service/Multitask/Execution/Runner/ChatRunner.php#named' => [6, 'ModelConfigService::resolveUsableModelId'],
        'Service/Multitask/Execution/Runner/ChatRunner.php#provider' => [1, 'ModelConfigService::resolveUsableModelId'],
        'Service/Multitask/TaskPlanner.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Project/Board/ProjectBoardCall.php#provider' => [1, 'Runs on the model ProjectSideModel names for the side calls of a project; another model only when the board eval, a console command an operator runs, names one.'],
        'Service/Project/File/ProjectSortCall.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Research/Eval/B0Adapter.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Research/Run/ConfigResearchModelLookup.php#row' => [1, 'GroupPolicyService::isModelAllowed'],
        'Service/Research/Run/ResearchDirectAnswer.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Research/Run/Stage/AiFacadeResearchLeadCaller.php#provider' => [1, 'Is handed the model of a research run, which ConfigResearchModelLookup picked, and that asks.'],
        'Service/Research/Run/Stage/AiFacadeResearchModelCaller.php#provider' => [1, 'Is handed the model of a research run, which ConfigResearchModelLookup picked, and that asks.'],
        'Service/Research/Spike/FacadeSpikeChat.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/SmartSearch/Index/SearchIndexEmbedder.php#named' => [1, self::SEARCH_VECTOR],
        'Service/SmartSearch/Provider/SemanticIndexProvider.php#named' => [1, self::SEARCH_VECTOR],
        'Service/SmartSearch/Provider/SettingsSearchProvider.php#named' => [1, self::SEARCH_VECTOR],
        'Service/SmartSearch/QueryVectors.php#named' => [6, self::SEARCH_VECTOR],
        'Service/SmartSearch/SearchModelConfigService.php#list' => [1, self::INSTALLATION],
        'Service/SmartSearch/SearchModelConfigService.php#row' => [1, self::INSTALLATION],
        'Service/Stt/SttModelResolver.php#list' => [2, 'ModelAllowListGuard::filterAllowed'],
        'Service/Stt/SttModelResolver.php#row' => [1, 'ModelAllowListGuard::assertAllowed'],
        'Service/Telegram/TelegramCallbackService.php#named' => [2, self::TURN_ASKS],
        'Service/Telegram/TelegramChatModels.php#list' => [1, 'GroupPolicyService::filterModelsByAllowList'],
        'Service/Tool/ChatApprovalAnswer.php#provider' => [1, 'ModelConfigService::getDefaultModel'],
        'Service/Usage/AiChatUsageMeter.php#row' => [1, self::PRICE],
        'Service/Usage/AiUsageSpecBuilder.php#row' => [1, self::PRICE],
        'Service/Usage/CostCalculationService.php#row' => [1, self::PRICE],
        'Service/Vision/VisionModelResolver.php#row' => [2, 'GroupPolicyService::seatReaches'],
        'Service/Voice/VoiceLiveSessionService.php#list' => [1, self::VOICE],
        'Service/Voice/VoiceLiveSessionService.php#named' => [1, self::VOICE],
        'Service/Voice/VoiceLiveSessionService.php#row' => [1, self::VOICE],
        'Service/Widget/WidgetSetupService.php#named' => [2, 'WidgetStepModel::reaches'],
        'Service/Widget/WidgetStepModel.php#provider' => [1, 'GroupPolicyService::seatReaches'],
        'Service/Widget/WidgetSummaryService.php#named' => [3, 'WidgetStepModel::reaches'],
    ];

    /**
     * The files that ask about a model without saying what it is for:
     * how often, and why the rule does not need the capability there.
     *
     * @var array<string, array{int, string}>
     */
    private const ASK_WITHOUT_A_CAPABILITY = [
        'Service/Api/OpenAiGatewayModels.php' => [1, 'The row carries the tag the route asks for, so it is asked about as what it is.'],
        'Service/Iam/Policy/ModelAllowListGuard.php' => [2, 'The rows come from a route of the API that takes one tag, so each is asked about as what it is; assertAllowed() has asked with the capability before.'],
        'Service/Message/Handler/Media/MediaModelResolver.php' => [1, 'A media turn names a media row, which is asked about as what it is; a named chat or vision row is asked about by its plan with or without the capability.'],
        'Service/Model/ModelDefaultsService.php' => [1, 'assertSeatReaches() asks with the capability before this line.'],
        'Service/Model/PromptModelEligibilityValidator.php' => [1, 'A task prompt names a chat row or a media row, each asked about as what it is; the chat turn asks with the capability when the prompt is used.'],
        'Service/Research/Run/ConfigResearchModelLookup.php' => [1, 'Only a chat row gets this far, and a chat row is asked about by its plan with or without the capability.'],
    ];

    /** Guard against a pass because the scan read nothing. */
    private const MIN_EXPECTED_FILES = 1000;

    public function testEveryPlaceThatTakesAModelIsOnTheLedger(): void
    {
        $found = [];
        foreach ($this->sources() as $file => $code) {
            foreach (ModelTakers::in($code) as $family => $count) {
                $found[$file.'#'.$family] = $count;
            }
        }
        ksort($found);
        $listed = array_map(static fn (array $row): int => $row[0], self::TAKERS);
        ksort($listed);

        self::assertGreaterThan(self::MIN_EXPECTED_FILES, count($this->sources()), 'The scan read too few files to mean anything.');
        self::assertSame($listed, $found, 'A place takes a model and TAKERS does not know it, or TAKERS lists a place that is gone. Read the new place: does it ask whether the seat of the account reaches the model? Then write the row, with the question it asks or the sentence why it does not decide access.');
    }

    public function testAPlaceThatSaysItAsksDoes(): void
    {
        $sources = $this->sources();
        $wrong = [];
        foreach (self::TAKERS as $place => [, $answer]) {
            if (!self::isAQuestion($answer)) {
                self::assertMatchesRegularExpression('/^[A-Z].{30,}\.$/', $answer, $place.' needs a sentence.');
                continue;
            }
            [$file, $family] = explode('#', $place);
            [$class, $method] = explode('::', $answer);
            if (!in_array($method, self::QUESTIONS[$class] ?? [], true)) {
                $wrong[] = $place.': '.$answer.' is not a question this test knows';
            } elseif (!ModelTakers::calls($sources[$file] ?? '', $class, $method)) {
                $wrong[] = $place.': the file does not call '.$answer;
            } elseif ('stores' === $family && !in_array($answer, self::SEAT_ALONE, true)) {
                $wrong[] = $place.': a stored default asks the seat alone, and '.$answer.' does not';
            }
        }

        self::assertSame([], $wrong);
    }

    public function testAClassThatAsksForItsCallerAsksItself(): void
    {
        $sources = $this->sources();
        $files = [];
        foreach (array_keys($sources) as $file) {
            $files[basename($file, '.php')] = $file;
        }
        $silent = [];
        foreach (array_slice(array_keys(self::QUESTIONS), 2) as $class) {
            self::assertArrayHasKey($class, $files);
            $asks = false;
            foreach (self::QUESTIONS as $other => $methods) {
                foreach ($class === $other ? [] : $methods as $method) {
                    $asks = $asks || ModelTakers::calls($sources[$files[$class]], $other, $method);
                }
            }
            // The seat rule itself, for the class that asks about a model without an id.
            $asks = $asks || ModelTakers::calls($sources[$files[$class]], 'SeatModelPolicy', 'allowsAccount');
            if (!$asks) {
                $silent[] = $class;
            }
        }

        self::assertSame([], $silent, 'A class this test takes for a question asks nobody itself.');
    }

    public function testAQuestionWithoutACapabilityIsListedWithItsReason(): void
    {
        $found = [];
        foreach ($this->sources() as $file => $code) {
            if (1 !== preg_match('/\b(GroupPolicyService|ModelAllowListGuard)\b/', $code)) {
                continue;
            }
            $count = ModelTakers::questionsWithoutACapability($code);
            if ($count > 0) {
                $found[$file] = $count;
            }
        }
        ksort($found);
        $listed = array_map(static fn (array $row): int => $row[0], self::ASK_WITHOUT_A_CAPABILITY);
        ksort($listed);

        self::assertSame($listed, $found, 'A question about a model leaves out what the model is asked for. A row of a tag without a plan is then reached where a chat model is meant. Pass the capability, or list the call in ASK_WITHOUT_A_CAPABILITY with the reason.');
    }

    /**
     * The places this rule was added for, as their lines stood before the
     * seat was asked there and as they stand now, and lines no pattern
     * may count.
     *
     * @return iterable<string, array{string, array<string, int>, list<string>}>
     */
    public static function places(): iterable
    {
        yield 'a widget step used the model id stored with its prompt' => [
            '$storedModelId = (int) $customPrompt->getShortDescription(); if ($storedModelId > 0) { $modelId = $storedModelId; }'
            .' $provider = $this->modelConfigService->getProviderForModel($modelId);',
            ['provider' => 1, 'named' => 1],
            [],
        ];
        yield 'a widget step asks before it uses the stored id' => [
            'function __construct(private WidgetStepModel $stepModel) {} function f(): void { $storedModelId = (int) $customPrompt->getShortDescription();'
            .' if ($storedModelId > 0 && $this->stepModel->reaches($ownerId, $storedModelId)) { $modelId = $storedModelId; } }',
            ['named' => 1],
            ['WidgetStepModel::reaches'],
        ];
        yield 'a widget route stored the model id of the request' => [
            '$modelId = isset($data[\'modelId\']) ? (int) $data[\'modelId\'] : -1;',
            ['named' => 2],
            [],
        ];
        yield 'a widget route asks before it stores the id' => [
            'function __construct(private WidgetStepModel $stepModel) {} function f(): void { $modelId = $this->stepModel->storable($userId, $data[\'modelId\'] ?? null); }',
            ['named' => 1],
            ['WidgetStepModel::storable'],
        ];
        yield 'picture analysis let the next provider name its model' => [
            '$reportedModel = self::reportedModel($provider->getDefaultModels(), $candidateOptions, \'vision\');',
            ['builtin' => 1],
            [],
        ];
        yield 'picture analysis asks about the model of each provider' => [
            'function __construct(private ?SeatVisionCall $seat = null) {} function f(): void {'
            .' $refusal = $this->seat?->refusal($userId, $provider->getName(), self::reportedModel($provider->getDefaultModels(), $candidateOptions, \'vision\')); }',
            ['builtin' => 1],
            ['SeatVisionCall::refusal'],
        ];
        yield 'the gateway ran the chat model of an assistant as it was' => [
            '$resolvedModel = null !== $alias[\'chatModel\'] ? $this->resolvedFromEntity($alias[\'chatModel\']) : $this->resolveChatModel(null, $user->getId());',
            ['named' => 2],
            [],
        ];
        yield 'the gateway asks about the chat model of an assistant' => [
            'function __construct(private OpenAiGatewayModels $gatewayModels) {} function f(): void { $this->gatewayModels->ofAssistant($alias[\'chatModel\'], $requested, $userId); }',
            ['named' => 1],
            ['OpenAiGatewayModels::ofAssistant'],
        ];
        yield 'file analysis took the model a turn or its prompt names' => [
            '$requested = $context->classification[\'model_id\'] ?? null; $id = null !== $requested ? (int) $requested : $context->promptModelId();'
            .' $provider = $models->getProviderForModel($id);',
            ['provider' => 1, 'named' => 2],
            [],
        ];
        yield 'file analysis asks about a named model' => [
            'function choose(?GroupPolicyService $seat): void { $requested = $context->classification[\'model_id\'] ?? null;'
            .' if (!$seat->seatReaches($userId, (int) $requested, $capability)) { $requested = null; } }',
            ['named' => 1],
            ['GroupPolicyService::seatReaches'],
        ];
        yield 'the vision fallback took the best row of the catalogue' => [
            'return $this->modelRepository->findByFeature(\'vision\', \'chat\', true);',
            ['row' => 1],
            [],
        ];
        yield 'the vision fallback asks about each row' => [
            'function __construct(private ?GroupPolicyService $groupPolicy = null) {} function f(): void {'
            .' foreach ($this->modelRepository->findAllByFeature(\'vision\', \'chat\', true) as $model) { if ($this->groupPolicy->seatReaches($userId, (int) $model->getId(), self::CAPABILITY)) { return; } } }',
            ['row' => 1],
            ['GroupPolicyService::seatReaches'],
        ];
        yield 'a saved default did not ask the seat by itself' => [
            'function __construct(private ?GroupPolicyService $groupPolicyService = null) {} function f(): void {'
            .' if ($enabled && !$this->groupPolicyService->isModelAllowed($userId, (int) $modelId)) { throw $e; } $config->setGroup(\'DEFAULTMODEL\'); }',
            ['stores' => 1],
            [],
        ];
        yield 'a saved default asks the seat by itself' => [
            'function __construct(private ?ModelAllowListGuard $modelGuard = null) {} function f(): void {'
            .' $this->modelGuard?->assertIdInPlan($userId, (int) $modelId, $capability); $config->setGroup(\'DEFAULTMODEL\'); }',
            ['stores' => 1],
            ['ModelAllowListGuard::assertIdInPlan'],
        ];
        yield 'a default written through the repository' => [
            '$this->configRepository->setValue($userId, \'DEFAULTMODEL\', $capability, (string) $chosen);',
            ['stores' => 1],
            [],
        ];
        yield 'the rows of a tag, and a row by its catalog key' => [
            'foreach ($this->models->findActiveByTag(\'voice2voice\') as $model) { $bid = $this->models->findIdByCatalogKey($raw); }',
            ['row' => 1, 'list' => 1],
            [],
        ];
        yield 'the model of a prompt and of a stored message' => [
            '$a = (int) $promptMetadata[\'aiModel\']; $b = (int) $answer->getMeta(\'ai_chat_model_id\', \'0\'); $c = $options[\'override_model_id\'] ?? null;',
            ['named' => 3],
            [],
        ];
        yield 'a key that is written, not read' => [
            '$options[\'modelId\'] = $id; $classification[\'model_id\'] = $id; $row = [\'modelId\' => $id, \'aiModel\' => -1];',
            [],
            [],
        ];
        yield 'a key in an attribute and a pattern in a comment' => [
            '#[OA\JsonContent(required: [\'modelId\'])] function f(): void { /* $this->models->getProviderForModel($id) */ } // ->findByFeature(',
            [],
            [],
        ];
    }

    /**
     * @param array<string, int> $families  what the scan has to count in the text
     * @param list<string>       $questions the seat-alone questions the text asks
     */
    #[DataProvider('places')]
    public function testTheScanSeesAPlaceAndWhetherItAsks(string $code, array $families, array $questions): void
    {
        $code = '<?php '.$code;
        $asked = array_values(array_filter(self::SEAT_ALONE, static function (string $question) use ($code): bool {
            [$class, $method] = explode('::', $question);

            return ModelTakers::calls($code, $class, $method);
        }));

        self::assertSame($families, ModelTakers::in($code));
        self::assertSame($questions, $asked);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function questions(): iterable
    {
        yield 'a model asked about without its purpose' => ['$this->groupPolicy->isModelAllowed($userId, $modelId);', 1];
        yield 'the same with the capability' => ['$this->groupPolicy->isModelAllowed($userId, $modelId, $capability);', 0];
        yield 'a locked default with the capability' => ['$this->isModelAllowed($userId, $modelId, $capability, $lockedDefault);', 0];
        yield 'a list without its purpose' => ['$this->policy->filterModelsByAllowList($userId, $rows);', 1];
        yield 'a list with the capability' => ['$this->policy->filterModelsByAllowList($user->getId(), $rows, $capability);', 0];
        yield 'the seat alone, with a call inside an argument' => ['$policy->seatReaches($userId, (int) $model->getId(), self::CAPABILITY);', 0];
        yield 'the seat alone without its purpose' => ['$this->groupPolicy->seatReaches($message->getUserId(), $modelId);', 1];
        yield 'a named model without its purpose' => ['$this->allowList->assertAllowed($userId, $model, $requested);', 1];
        yield 'a named model with the capability' => ['$this->allowList->assertAllowed($userId, $model, trim($modelString), \'SOUND2TEXT\');', 0];
        yield 'a nullsafe call over several lines' => ["\$this->modelGuard?->assertIdInPlan(\n    \$userId,\n    (int) \$modelId,\n);", 1];
        yield 'the same with the capability and a trailing comma' => ["\$this->modelGuard?->assertIdInPlan(\n    \$userId,\n    (int) \$modelId,\n    \$capability,\n);", 0];
        yield 'two questions' => ['$a = $p->isModelAllowed($u, $m) && $p->isModelAllowed($u, f($m, 1));', 2];
        yield 'a declaration is no call' => ['public function isModelAllowed(?int $userId, int $modelId): bool { return true; }', 0];
        yield 'a comment is no call' => ['// $this->policy->isModelAllowed($userId, $modelId)', 0];
    }

    #[DataProvider('questions')]
    public function testTheScanCountsQuestionsThatLeaveTheCapabilityOut(string $code, int $count): void
    {
        self::assertSame($count, ModelTakers::questionsWithoutACapability('<?php '.$code));
    }

    /** Whether the answer of a row names a question, `Class::method`, and is no sentence. */
    private static function isAQuestion(string $answer): bool
    {
        return 1 === preg_match('/^\w+::\w+$/', $answer);
    }

    /**
     * Every PHP file under `src/`, by its path from there, in a fixed order.
     *
     * @return array<string, string>
     */
    private function sources(): array
    {
        static $sources = null;
        if (null !== $sources) {
            return $sources;
        }

        $root = dirname(__DIR__, 2).'/src';
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && 'php' === $file->getExtension()) {
                $sources[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($sources);

        return $sources;
    }
}
