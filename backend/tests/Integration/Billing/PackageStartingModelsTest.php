<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Service\Billing\BillingSetting;
use App\Service\ModelConfigService;
use App\Service\Stt\SttModelResolver;
use App\Tests\Support\SeatRuleStack;
use App\Tests\Trait\AuthenticatedTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Each plan starts on models of its own, on an installation that sells
 * plans and lets every account use every model: the model rule is off, as
 * the code ships it.
 *
 * Driven through the real kernel: the model a call without a named model
 * gets, what the AI Models page reads, and its reset. The models are rows
 * of the test provider, named for each level in the variable of the
 * setting, the way an operator names them.
 *
 * The default of the installation is `pro` for a chat and for analysis,
 * `picture` for an image and `listen` for a transcription. EDU starts its
 * chat on `edu` and its transcriptions on `listen-two`. CORE starts its
 * chat on `core` and its images on `picture-two`. PRO starts its chat on
 * `pro` and its analysis on `core`. TEAM is not named.
 */
final class PackageStartingModelsTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SeatRuleStack;

    protected function setUp(): void
    {
        $this->switchTheSeatRuleOn();
        $this->store(BillingSetting::SEAT_MODEL_RULES, 'false');
        // The older chat setting names nothing, so the chat model of EDU comes from the map alone.
        $this->store(BillingSetting::SEAT_DEFAULT_CHAT, '{}');
        $this->addRow('picture', 'text2pic', 0.04);
        $this->addRow('picture-two', 'text2pic', 0.08);
        $this->addRow('listen', 'sound2text', 0.01);
        $this->addRow('listen-two', 'sound2text', 0.02);
        foreach (['CHAT', 'ANALYZE'] as $capability) {
            $this->setGlobalDefault($capability, $this->rowIds['pro']);
        }
        $this->setGlobalDefault('TEXT2PIC', $this->rowIds['picture']);
        $this->setGlobalDefault('SOUND2TEXT', $this->rowIds['listen']);
        $this->pin(BillingSetting::SEAT_DEFAULT_MODELS, (string) json_encode([
            'EDU' => ['CHAT' => $this->keyOf('edu', 'chat'), 'SOUND2TEXT' => $this->keyOf('listen-two', 'sound2text')],
            'CORE' => ['CHAT' => $this->keyOf('core', 'chat'), 'TEXT2PIC' => $this->keyOf('picture-two', 'text2pic')],
            'PRO' => ['CHAT' => $this->keyOf('pro', 'chat'), 'ANALYZE' => $this->keyOf('core', 'chat')],
        ]));
    }

    protected function tearDown(): void
    {
        $this->putEverythingBack();
        parent::tearDown();
    }

    public function testACallWithoutANamedModelGetsTheModelOfThePlanOfTheAccount(): void
    {
        $models = static::getContainer()->get(ModelConfigService::class);
        $edu = $this->account('EDU')['id'];
        $core = $this->account('CORE')['id'];
        $pro = $this->account('PRO')['id'];
        $team = $this->account('TEAM')['id'];

        self::assertSame($this->rowIds['edu'], $models->getDefaultModel('CHAT', $edu));
        self::assertSame($this->rowIds['core'], $models->getDefaultModel('CHAT', $core));
        self::assertSame($this->rowIds['pro'], $models->getDefaultModel('CHAT', $pro));
        self::assertSame($this->rowIds['pro'], $models->getDefaultModel('CHAT', $team), 'a level that is not named starts on the default of the installation');

        self::assertSame($this->rowIds['picture-two'], $models->getDefaultModel('TEXT2PIC', $core));
        self::assertSame($this->rowIds['picture'], $models->getDefaultModel('TEXT2PIC', $edu), 'a capability the plan does not name starts on the default of the installation');
        self::assertSame($this->rowIds['core'], $models->getDefaultModel('ANALYZE', $pro));
        self::assertSame($this->rowIds['pro'], $models->getDefaultModel('ANALYZE', $edu));
    }

    public function testAReaderOfTheConfiguredDefaultGetsTheModelOfThePlanToo(): void
    {
        $models = static::getContainer()->get(ModelConfigService::class);
        $edu = $this->account('EDU')['id'];
        $core = $this->account('CORE');
        $team = $this->account('TEAM')['id'];

        // Research, the transcription endpoint, the API gateway and the desktop catalog read this.
        self::assertSame($this->rowIds['edu'], $models->getConfiguredDefaultModel('CHAT', $edu));
        self::assertSame($this->rowIds['picture-two'], $models->getConfiguredDefaultModel('TEXT2PIC', $core['id']));
        self::assertSame($this->rowIds['picture'], $models->getConfiguredDefaultModel('TEXT2PIC', $edu), 'a capability the plan does not name keeps the stored default');
        self::assertSame($this->rowIds['pro'], $models->getConfiguredDefaultModel('CHAT', $team), 'so does a level that is not named');

        $transcription = static::getContainer()->get(SttModelResolver::class);
        self::assertSame($this->rowIds['listen-two'], $transcription->resolve(null, $edu)['model_id'], 'a transcription without a named model runs on the model of the plan');
        self::assertSame($this->rowIds['listen'], $transcription->resolve(null, $core['id'])['model_id']);

        $this->authenticateClient($this->client, $core['user']);
        $this->sendJson('POST', '/api/v1/config/models/defaults', ['defaults' => ['CHAT' => $this->rowIds['pro']]]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame($this->rowIds['pro'], $models->getConfiguredDefaultModel('CHAT', $core['id']), 'the person chose a model, and that is what is configured');
    }

    public function testAnAccountThatChangesItsPlanStartsOnTheModelsOfTheNewOne(): void
    {
        $models = static::getContainer()->get(ModelConfigService::class);
        $account = $this->account('EDU')['id'];
        self::assertSame($this->rowIds['edu'], $models->getDefaultModel('CHAT', $account));

        $this->moveTo($account, 'CORE');

        self::assertSame($this->rowIds['core'], $models->getDefaultModel('CHAT', $account), 'nothing was stored for the account, so nothing holds it on the old model');
        self::assertSame($this->rowIds['picture-two'], $models->getDefaultModel('TEXT2PIC', $account));
    }

    public function testThePageNamesThePlanAndTheDefaultsThatComeFromIt(): void
    {
        $core = $this->account('CORE');
        $this->authenticateClient($this->client, $core['user']);

        $read = $this->sendJson('GET', '/api/v1/config/models/defaults', []);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) json_encode($read));
        self::assertSame(['level' => 'CORE', 'name' => 'CORE'], $read['plan']);
        self::assertSame($this->rowIds['core'], $read['defaults']['CHAT']);
        self::assertSame('plan', $read['sources']['CHAT']);
        self::assertSame($this->rowIds['picture-two'], $read['defaults']['TEXT2PIC']);
        self::assertSame('plan', $read['sources']['TEXT2PIC']);
        self::assertSame($this->rowIds['pro'], $read['defaults']['ANALYZE']);
        self::assertSame('admin', $read['sources']['ANALYZE'], 'the plan names no model for analysis');
    }

    public function testAnAccountOnALevelThatIsNotNamedReadsNoPlan(): void
    {
        $team = $this->account('TEAM');
        $this->authenticateClient($this->client, $team['user']);

        $read = $this->sendJson('GET', '/api/v1/config/models/defaults', []);

        self::assertNull($read['plan']);
        self::assertSame($this->rowIds['pro'], $read['defaults']['CHAT']);
        self::assertSame('admin', $read['sources']['CHAT']);
    }

    public function testThePersonMayChooseAnyModelAndTheResetTakesThemBackToTheirPlan(): void
    {
        $core = $this->account('CORE');
        $this->authenticateClient($this->client, $core['user']);

        // Every account reaches every model: CORE stores the dearest chat model and the other image model.
        $saved = $this->sendJson('POST', '/api/v1/config/models/defaults', ['defaults' => ['CHAT' => $this->rowIds['pro'], 'TEXT2PIC' => $this->rowIds['picture']]]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) json_encode($saved));
        $read = $this->sendJson('GET', '/api/v1/config/models/defaults', []);
        self::assertSame($this->rowIds['pro'], $read['defaults']['CHAT']);
        self::assertSame('user', $read['sources']['CHAT']);
        self::assertSame($this->rowIds['picture'], $read['defaults']['TEXT2PIC']);
        self::assertCount(2, $this->ownDefaults($core['id']));

        $reset = $this->sendJson('POST', '/api/v1/config/models/defaults/reset', []);

        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) json_encode($reset));
        self::assertSame(['level' => 'CORE', 'name' => 'CORE'], $reset['plan']);
        self::assertSame($this->rowIds['core'], $reset['defaults']['CHAT']);
        self::assertSame($this->rowIds['picture-two'], $reset['defaults']['TEXT2PIC']);
        self::assertSame([], $this->ownDefaults($core['id']), 'the reset stores nothing: the account follows its plan');
        $read = $this->sendJson('GET', '/api/v1/config/models/defaults', []);
        self::assertSame($this->rowIds['core'], $read['defaults']['CHAT']);
        self::assertSame('plan', $read['sources']['CHAT']);
        self::assertSame('plan', $read['sources']['TEXT2PIC']);
    }

    public function testWithNoStartingModelsNamedEveryLevelStartsOnTheDefaultsOfTheInstallation(): void
    {
        $this->pin(BillingSetting::SEAT_DEFAULT_MODELS, '{}');
        $this->store(BillingSetting::SEAT_DEFAULT_CHAT, '{}');
        $models = static::getContainer()->get(ModelConfigService::class);
        $core = $this->account('CORE');

        self::assertSame($this->rowIds['pro'], $models->getDefaultModel('CHAT', $core['id']));
        $this->authenticateClient($this->client, $core['user']);
        self::assertNull($this->sendJson('GET', '/api/v1/config/models/defaults', [])['plan']);
    }

    /** The catalog key of a row of this test, as an operator writes it. */
    private function keyOf(string $name, string $tag): string
    {
        return 'test:'.strtolower($this->rowNames[$name]).':'.$tag;
    }

    /**
     * @return array<string, string> capability → the stored default of the account itself
     */
    private function ownDefaults(int $userId): array
    {
        return $this->connection()->fetchAllKeyValue("SELECT BSETTING, BVALUE FROM BCONFIG WHERE BOWNERID = ? AND BGROUP = 'DEFAULTMODEL'", [$userId]);
    }
}
