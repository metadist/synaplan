<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * "May this account use this model" has one answer, and nothing under
 * `src/` gives its own.
 *
 * The answer comes from `GroupPolicyService::isModelAllowed()` for one
 * model and `GroupPolicyService::filterModelsByAllowList()` for a list.
 * Both ask the seat of the account first and its group allow-list second.
 * `ModelAllowListGuard` is the same answer for a model an API request
 * names. So a rule added there reaches every path that picks a model, and
 * a path added next month gets it as well.
 *
 * A place that takes a model id from a request or from a stored object of
 * an account, and has no other check to make, asks the seat rule alone:
 * `GroupPolicyService::seatReaches()`, or `assertInPlan()` and
 * `assertIdInPlan()` of the guard where a refusal is the answer.
 *
 * This is a source scan. The lists below name every file that asks today,
 * so a new caller shows up in the diff of this test and is read in review.
 * A file that reads the seat rule or the allow-list by itself, to decide
 * on its own, fails the scan: ask one of the two methods instead.
 *
 * {@see SeatModelTakersTest} is the other half. It finds the places that
 * take a model and holds each to asking, or to a sentence why it does not
 * decide access.
 */
final class SeatModelCallersTest extends TestCase
{
    /**
     * The files that call one of the two methods, and which.
     *
     * @var array<string, list<string>>
     */
    private const CALLERS_OF_THE_TWO_METHODS = [
        // The other models offered for a task whose model keeps failing.
        'AI/Health/ModelAlternatives.php' => ['isModelAllowed'],
        // The model an admin moves a default to.
        'Service/Admin/DefaultModelMover.php' => ['isModelAllowed'],
        // Hands the answer to the seat default, so that asks here too.
        'Service/Iam/Policy/GroupPolicyService.php' => ['isModelAllowed'],
        // A model an API request names, and the lists of the API.
        'Service/Iam/Policy/ModelAllowListGuard.php' => ['filterModelsByAllowList', 'isModelAllowed'],
        // The model list of the desktop app.
        'Service/Model/CapabilityCatalog.php' => ['filterModelsByAllowList'],
        // A default a person saves.
        'Service/Model/ModelDefaultsService.php' => ['isModelAllowed'],
        // The picker.
        'Service/Model/ModelListingService.php' => ['filterModelsByAllowList'],
        // Every default and every stored model id: the chat turn, "Again", a widget, a prompt, multitask.
        'Service/ModelConfigService.php' => ['isModelAllowed'],
        // The models of a research run.
        'Service/Research/Run/ConfigResearchModelLookup.php' => ['isModelAllowed'],
        // The model buttons of the Telegram bot.
        'Service/Telegram/TelegramChatModels.php' => ['filterModelsByAllowList'],
    ];

    /**
     * The files that ask the seat rule alone, and with which question.
     *
     * @var array<string, list<string>>
     */
    private const CALLERS_OF_THE_SEAT_ALONE = [
        // The published assistants the API lists for a caller, each by its chat model.
        'Service/Agent/AssistantAliasResolver.php' => ['assertInPlan'],
        // The chat model a published assistant brings to the caller of the API.
        'Service/Api/OpenAiGatewayModels.php' => ['assertInPlan'],
        // Its own two steps: `assertAllowed()` asks the seat first, and an id is asked about as its row.
        'Service/Iam/Policy/ModelAllowListGuard.php' => ['assertInPlan'],
        // A model a turn or its task prompt names for an analysis.
        'Service/Message/FileAnalysis/AnalysisModel.php' => ['seatReaches'],
        // A model a turn or its task prompt names for a media request.
        'Service/Message/Handler/Media/MediaModelResolver.php' => ['seatReaches'],
        // A default a person saves.
        'Service/Model/ModelDefaultsService.php' => ['assertIdInPlan'],
        // The model a task prompt is saved with.
        'Service/Model/PromptModelEligibilityValidator.php' => ['assertIdInPlan'],
        // The last resort of picture analysis.
        'Service/Vision/VisionModelResolver.php' => ['seatReaches'],
        // The model a widget step stores with its prompt, when it is saved and when it is used.
        'Service/Widget/WidgetStepModel.php' => ['assertIdInPlan', 'seatReaches'],
    ];

    /**
     * The files that hold the guard: the public routes and what they
     * list, and the places that refuse a model a person saves.
     *
     * @var list<string>
     */
    private const HOLD_THE_GUARD = [
        'AI/Messages/MessagesModelResolver.php',
        'Service/Agent/AssistantAliasResolver.php',
        'Service/Api/OpenAiGatewayModels.php',
        'Service/Api/OpenAiModelList.php',
        'Service/Desktop/DesktopGeneratedMediaService.php',
        'Service/Media/MediaModelGate.php',
        'Service/Model/ModelDefaultsService.php',
        'Service/Model/PromptModelEligibilityValidator.php',
        'Service/Stt/SttModelResolver.php',
        'Service/Widget/WidgetStepModel.php',
    ];

    /**
     * The files that hold the seat rule, and whether they may ask it if a
     * model is allowed. The two that give the answer may, and the two that
     * are asked about a model by its name, before a provider is called with
     * it. The others read the level of an account or the models of a plan.
     *
     * @var array<string, bool>
     */
    private const HOLD_THE_SEAT_RULE = [
        'Service/Iam/Policy/GroupPolicyService.php' => true,
        'Service/Iam/Policy/ModelAllowListGuard.php' => true,
        // The frontier models each plan includes, for the plans answer.
        'Service/Billing/PlanFrontierModels.php' => false,
        // The model a provider would answer with when a chat call names none, which has a name and no id.
        'Service/Billing/SeatChatCall.php' => true,
        // The level of the account, for the model it starts on.
        'Service/Billing/SeatDefaultModel.php' => false,
        // The model a provider would read a picture with, which has a name and no id.
        'Service/Billing/SeatVisionCall.php' => true,
    ];

    /**
     * The files that ask what a level reaches, without an account and
     * without asking whether the rule acts. That answers what a plan
     * includes, never whether an account may use a model.
     *
     * @var list<string>
     */
    private const ASK_WHAT_A_LEVEL_REACHES = [
        'Service/Billing/PlanFrontierModels.php',
    ];

    /**
     * The files that read the settings of the seat rule.
     *
     * @var list<string>
     */
    private const READ_THE_SEAT_SETTINGS = [
        'Service/Billing/SeatDefaultModel.php',
        'Service/Billing/SeatModelPolicy.php',
    ];

    /**
     * The files that read the allow-list of an account.
     *
     * @var list<string>
     */
    private const READ_THE_ALLOW_LIST = [
        'Service/Iam/Policy/GroupPolicyService.php',
    ];

    public function testOnlyTheKnownCallersAskTheTwoMethods(): void
    {
        $found = [];
        foreach ($this->sources() as $file => $code) {
            if (preg_match_all('/->(isModelAllowed|filterModelsByAllowList)\(/', $code, $matches) > 0) {
                $methods = array_values(array_unique($matches[1]));
                sort($methods);
                $found[$file] = $methods;
            }
        }
        ksort($found);
        $known = self::CALLERS_OF_THE_TWO_METHODS;
        ksort($known);

        self::assertSame($known, $found, 'A file asks whether a model is allowed and is not on the list, or the list names a file that no longer asks. Change CALLERS_OF_THE_TWO_METHODS in the same pull request.');
    }

    public function testOnlyTheKnownCallersAskTheSeatAlone(): void
    {
        $found = [];
        foreach ($this->sources() as $file => $code) {
            if (preg_match_all('/->(seatReaches|assertInPlan|assertIdInPlan)\(/', $code, $matches) > 0) {
                $methods = array_values(array_unique($matches[1]));
                sort($methods);
                $found[$file] = $methods;
            }
        }
        ksort($found);
        $known = self::CALLERS_OF_THE_SEAT_ALONE;
        ksort($known);

        self::assertSame($known, $found, 'A file asks the seat rule alone and is not on the list, or the list names a file that no longer asks. Change CALLERS_OF_THE_SEAT_ALONE in the same pull request.');
    }

    public function testOnlyTheKnownFilesHoldTheGuard(): void
    {
        self::assertSame(self::HOLD_THE_GUARD, $this->filesHolding('ModelAllowListGuard'));
    }

    public function testOnlyTheKnownFilesHoldTheSeatRule(): void
    {
        $known = array_keys(self::HOLD_THE_SEAT_RULE);
        sort($known);

        self::assertSame($known, $this->filesHolding('SeatModelPolicy'));
    }

    public function testOnlyTheKnownFilesAskTheSeatRuleWhetherAModelIsAllowed(): void
    {
        $asking = [];
        $sources = $this->sources();
        foreach (self::HOLD_THE_SEAT_RULE as $file => $mayAsk) {
            self::assertArrayHasKey($file, $sources);
            $asks = 1 === preg_match('/->(allows|allowsAccount|allowsUnlisted)\(/', $sources[$file]);
            if ($asks !== $mayAsk) {
                $asking[] = $file.($asks ? ' asks the seat rule whether a model is allowed' : ' no longer asks the seat rule');
            }
        }

        self::assertSame([], $asking);
    }

    public function testOnlyThePlansAnswerAsksWhatALevelReaches(): void
    {
        $askers = [];
        foreach ($this->sources() as $file => $code) {
            if (1 === preg_match('/->levelReaches\(/', $code)) {
                $askers[] = $file;
            }
        }

        self::assertSame(self::ASK_WHAT_A_LEVEL_REACHES, $askers, 'A file asks what a level reaches. That answer does not know whether the rule acts or which account asks: ask allows() or allowsAccount() for an account.');
    }

    public function testOnlyTheSeatRuleReadsItsSettings(): void
    {
        self::assertSame(self::READ_THE_SEAT_SETTINGS, $this->filesHolding('SeatModelRules'));
    }

    public function testOnlyTheTwoMethodsReadTheAllowListOfAnAccount(): void
    {
        $readers = [];
        foreach ($this->sources() as $file => $code) {
            if (1 === preg_match('/->allowedCatalogKeys\(/', $code)) {
                $readers[] = $file;
            }
        }

        self::assertSame(self::READ_THE_ALLOW_LIST, $readers);
    }

    public function testOnlyThePickerAsksWhatTheSeatLeavesOut(): void
    {
        $callers = [];
        foreach ($this->sources() as $file => $code) {
            if (1 === preg_match('/->seatLockedRows\(/', $code)) {
                $callers[] = $file;
            }
        }
        self::assertSame(['Service/Model/ModelListingService.php'], $callers, 'seatLockedRows() names the models a higher plan would open, for the picker to show locked. It decides nothing: ask isModelAllowed() or filterModelsByAllowList() for that.');
    }

    public function testTheOneCallOfTheSeatDefaultIsInTheModelConfigService(): void
    {
        $callers = [];
        foreach ($this->sources() as $file => $code) {
            if (1 === preg_match('/->seatDefaultModel\(/', $code)) {
                $callers[] = $file;
            }
        }

        self::assertSame(['Service/ModelConfigService.php'], $callers);
    }

    /**
     * The files that take the class as a constructor argument or a
     * property, without the file that declares it.
     *
     * @return list<string>
     */
    private function filesHolding(string $class): array
    {
        $files = [];
        foreach ($this->sources() as $file => $code) {
            if (basename($file, '.php') !== $class && 1 === preg_match('/\b'.preg_quote($class, '/').'\s+\$\w+/', $code)) {
                $files[] = $file;
            }
        }

        return $files;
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
