<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\DTO\CostResult;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Model;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Exception\VoiceLiveRejectedException;
use App\Module\Probe\SidecarHealthProbeInterface;
use App\Module\Sidecar\LiveVoiceModule;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Infrastructure\RedisService;
use App\Service\Message\MessageProcessor;
use App\Service\ModelConfigService;
use App\Service\Usage\CostCalculationService;
use App\Service\Voice\VoiceLiveArtifact;
use App\Service\Voice\VoiceLiveAttachments;
use App\Service\Voice\VoiceLiveCompatibleEndpoint;
use App\Service\Voice\VoiceLiveConcurrency;
use App\Service\Voice\VoiceLiveDelegationService;
use App\Service\Voice\VoiceLiveInstructions;
use App\Service\Voice\VoiceLiveInternalAuth;
use App\Service\Voice\VoiceLiveQuestion;
use App\Service\Voice\VoiceLiveTicketService;
use App\Service\Voice\VoiceLiveTypedTurn;
use App\Service\Voice\VoiceLiveUsageService;
use App\Service\Voice\VoiceTranscriptWriter;
use App\Service\Voice\VoiceTurnSegmenter;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

final class VoiceLiveGatewayTest extends TestCase
{
    public function testTurnsSplitOnSilenceAndSpeakerChanges(): void
    {
        $turns = (new VoiceTurnSegmenter())->segment([
            ['role' => 'user', 'text' => 'Hello', 'startMs' => 0, 'endMs' => 400],
            ['role' => 'user', 'text' => 'there', 'startMs' => 500, 'endMs' => 800],
            ['role' => 'assistant', 'text' => 'Hi', 'startMs' => 900, 'endMs' => 1200],
            ['role' => 'user', 'text' => 'Later', 'startMs' => 4000, 'endMs' => 4500],
        ]);

        self::assertSame('Hello there', $turns[0]['text']);
        self::assertSame('assistant', $turns[1]['role']);
        self::assertSame('Later', $turns[2]['text']);
        self::assertCount(3, $turns);
    }

    public function testASpokenTurnThatExtendsTheStoredQuestionIsTheSameTurn(): void
    {
        $segmenter = new VoiceTurnSegmenter();

        self::assertSame('Wie ist der Verkehr, bitte?', $segmenter->sameTurn('wie ist der  Verkehr', 'Wie ist der Verkehr, bitte?'));
        self::assertSame('Wie ist der Verkehr, bitte?', $segmenter->sameTurn('Wie ist der Verkehr, bitte?', 'Wie ist der Verkehr'));
        self::assertNull($segmenter->sameTurn('Wie ist der Verkehr?', 'Danke, tschüss'));
        self::assertNull($segmenter->sameTurn('', 'Hallo'));
    }

    public function testATicketCanBeRedeemedOnce(): void
    {
        $redis = $this->createStub(RedisService::class);
        $redis->method('setIfAbsent')->willReturnOnConsecutiveCalls(true, false);
        $tickets = new VoiceLiveTicketService($redis, 'secret-secret-secret-secret-32b!!');

        $token = $tickets->mint(4, 9);
        self::assertSame(['userId' => 4, 'sessionId' => 9], $tickets->redeem($token));

        $this->expectException(VoiceLiveRejectedException::class);
        $tickets->redeem($token);
    }

    public function testInternalHmacRejectsABadSignature(): void
    {
        $auth = new VoiceLiveInternalAuth('secret-secret-secret-secret-32b!!', new NullLogger());
        $body = '{"ok":true}';
        $request = Request::create('/internal/voice/tickets/redeem', 'POST', content: $body);
        $request->headers->set('X-Voice-Timestamp', (string) time());
        $request->headers->set('X-Voice-Signature', hash_hmac('sha256', 'nope', 'secret-secret-secret-secret-32b!!'));

        $this->expectException(VoiceLiveRejectedException::class);
        $auth->assertValid($request);
    }

    public function testInternalHmacAcceptsTheTimestampMethodPathAndBody(): void
    {
        $secret = 'secret-secret-secret-secret-32b!!';
        $auth = new VoiceLiveInternalAuth($secret, new NullLogger());
        $body = '{"ok":true}';
        $timestamp = (string) time();
        $request = Request::create('/internal/voice/tickets/redeem', 'POST', content: $body);
        $request->headers->set('X-Voice-Timestamp', $timestamp);
        $request->headers->set('X-Voice-Signature', hash_hmac('sha256', "v2\n".$timestamp."\nPOST\n/internal/voice/tickets/redeem\n".$body, $secret));

        $this->expectNotToPerformAssertions();
        $auth->assertValid($request);
    }

    public function testInternalHmacStillAcceptsAnOlderGatewayAndWarns(): void
    {
        $secret = 'secret-secret-secret-secret-32b!!';
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (LogLevel::WARNING === $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $body = '{"ok":true}';
        $timestamp = (string) time();
        $request = Request::create('/internal/voice/sessions/7/closed', 'POST', content: $body);
        $request->headers->set('X-Voice-Timestamp', $timestamp);
        $request->headers->set('X-Voice-Signature', hash_hmac('sha256', $timestamp."\n".$body, $secret));

        (new VoiceLiveInternalAuth($secret, $logger))->assertValid($request);

        self::assertCount(1, $logger->warnings);
        self::assertStringContainsString('Rebuild the voice sidecar', $logger->warnings[0]);
    }

    public function testTheModuleStaysOffUntilTheGatewayAndAModelAreReady(): void
    {
        $probe = $this->createStub(SidecarHealthProbeInterface::class);
        $models = $this->createStub(ModelRepository::class);
        $keys = $this->createStub(ProviderKeyStore::class);
        $off = new LiveVoiceModule($probe, '', '', $models, $keys);
        self::assertFalse($off->isConfigured());

        $model = (new Model())->setService('OpenAI')->setTag('voice2voice')->setActive(1);
        $readyModels = $this->createStub(ModelRepository::class);
        $readyModels->method('findActiveByTag')->willReturn([$model]);
        $readyKeys = $this->createStub(ProviderKeyStore::class);
        $readyKeys->method('getStatus')->willReturn([
            'configured' => true,
            'source' => 'env',
            'origin' => null,
            'maskedKey' => 'sk-secret',
            'hasSecret' => false,
        ]);
        $on = new LiveVoiceModule($probe, 'http://voice:8096', 'secret', $readyModels, $readyKeys);

        self::assertTrue($on->isConfigured());
    }

    public function testACompatibleSocketCountsWithoutAProviderKey(): void
    {
        $probe = $this->createStub(SidecarHealthProbeInterface::class);
        $model = (new Model())->setService('Compatible')->setTag('voice2voice')->setActive(1);
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTag')->willReturn([$model]);
        $keys = $this->createStub(ProviderKeyStore::class);
        $keys->method('getStatus')->willReturn([
            'configured' => false,
            'source' => 'none',
            'origin' => null,
            'maskedKey' => '',
            'hasSecret' => false,
        ]);
        $hidden = new LiveVoiceModule($probe, 'http://voice:8096', 'secret', $models, $keys, new VoiceLiveCompatibleEndpoint('https://gpu.example'));
        self::assertFalse($hidden->isConfigured());
        $shown = new LiveVoiceModule($probe, 'http://voice:8096', 'secret', $models, $keys, new VoiceLiveCompatibleEndpoint('wss://gpu.example/v1/realtime'));
        self::assertTrue($shown->isConfigured());
    }

    public function testACompatibleGpuAllowsFourSockets(): void
    {
        $redis = $this->createStub(RedisService::class);
        $redis->method('increment')->willReturn(5);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn(null);

        $this->expectException(VoiceLiveRejectedException::class);
        (new VoiceLiveConcurrency($redis, $config, ProviderCatalog::builtIn()))->acquire('compatible');
    }

    public function testConcurrencyRefusesTheFiftyFirstOpenAiSocket(): void
    {
        $redis = $this->createStub(RedisService::class);
        $redis->method('increment')->willReturn(51);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn(null);

        $this->expectException(VoiceLiveRejectedException::class);
        (new VoiceLiveConcurrency($redis, $config, ProviderCatalog::builtIn()))->acquire('OpenAI');
    }

    public function testDelegationChargesTheVoiceRowAndSkipsAMessagesRowPath(): void
    {
        $processor = $this->createMock(MessageProcessor::class);
        $processor->expects($this->once())->method('process')->with(
            $this->isInstanceOf(Message::class),
            self::callback(static fn (array $options): bool => true === ($options['incognito'] ?? false)
                && 'live_voice' === ($options['source'] ?? '')
                && true === ($options['defer_routing'] ?? false)),
        )->willReturn([
            'success' => true,
            'response' => [
                'content' => 'It is four.',
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4],
                'metadata' => ['model_id' => 5, 'provider' => 'groq', 'model' => 'llama'],
            ],
        ]);

        $usage = $this->createMock(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(true);
        $usage->expects($this->once())->method('addAnswer')->with(
            $this->isInstanceOf(VoiceSession::class),
            '0.010000',
            3,
            4,
        );

        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0.010000', '0.004000', '0.006000', '0.000000', [], 3));

        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));

        $service = new VoiceLiveDelegationService(
            $processor,
            $usage,
            $this->createStub(VoiceTranscriptWriter::class),
            $costs,
            $this->createStub(ModelConfigService::class),
            $users,
            new NullLogger(),
        );

        $session = (new VoiceSession())->setUserId(4)->setStatus('live');
        $answer = $service->answer($session, VoiceLiveQuestion::spoken('What time is it?'));

        self::assertSame('It is four.', $answer['text']);
        self::assertSame([], $answer['facts']);
    }

    public function testASentenceSpokenWhileTheAnswerIsWrittenIsNotReturnedAgain(): void
    {
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturnCallback(static function (Message $message, array $options): array {
            $listener = $options['answer_listener'] ?? null;
            self::assertIsCallable($listener);
            $listener('The shops in the old town close ');
            $listener('at six. On Sunday they stay closed');

            return [
                'success' => true,
                'response' => [
                    'content' => 'The shops in the old town close at six. On Sunday they stay closed.',
                    'usage' => [],
                    'metadata' => ['model_id' => 5],
                ],
            ];
        });

        $usage = $this->createStub(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(true);
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0.010000', '0.004000', '0.006000', '0.000000', [], 3));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));

        $service = new VoiceLiveDelegationService(
            $processor,
            $usage,
            $this->createStub(VoiceTranscriptWriter::class),
            $costs,
            $this->createStub(ModelConfigService::class),
            $users,
            new NullLogger(),
        );

        $said = [];
        $answer = $service->answer(
            (new VoiceSession())->setUserId(4)->setStatus('live'),
            VoiceLiveQuestion::spoken('When do the shops close?'),
            static function (string $sentence) use (&$said): void {
                $said[] = $sentence;
            },
        );

        self::assertSame(['The shops in the old town close at six.'], $said);
        self::assertSame('On Sunday they stay closed.', $answer['text']);
    }

    public function testDelegationKeepsOnlyTheQuestionAndLeavesTheReplyToTheSpokenTranscript(): void
    {
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturn([
            'success' => true,
            'response' => ['content' => 'It is four.', 'usage' => [], 'metadata' => ['model_id' => 5]],
        ]);
        $usage = $this->createStub(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(false);
        $usage->method('chargedAmount')->willReturn('0.000000');
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0', '0', '0', '0', [], 0));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));

        $transcripts = $this->createMock(VoiceTranscriptWriter::class);
        $transcripts->expects($this->once())->method('record')->with(
            $this->isInstanceOf(VoiceSession::class),
            self::callback(static fn (array $turns): bool => 1 === count($turns) && 'user' === $turns[0]['role']),
        )->willReturn(null);

        $service = new VoiceLiveDelegationService($processor, $usage, $transcripts, $costs, $this->createStub(ModelConfigService::class), $users, new NullLogger());
        $answer = $service->answer((new VoiceSession())->setUserId(4)->setStatus('live'), VoiceLiveQuestion::spoken('What time is it?'));

        self::assertSame('It is four.', $answer['text']);
    }

    public function testATypedMessageIsStoredAsItsOwnRowWithItsFilesAndNamesThatRow(): void
    {
        $stored = (new Message())->setUserId(4)->setDirection('IN')->setText('What is in this file?');
        (new \ReflectionProperty($stored, 'id'))->setValue($stored, 41);
        $file = (new File())->setUserId(4);

        $processor = $this->createMock(MessageProcessor::class);
        $processor->expects($this->once())->method('process')->with(
            self::callback(static fn (Message $message): bool => $message === $stored && [$file] === $message->getFiles()->toArray()),
        )->willReturn([
            'success' => true,
            'response' => ['content' => 'It is an invoice.', 'usage' => [], 'metadata' => ['model_id' => 5]],
        ]);
        $usage = $this->createStub(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(false);
        $usage->method('chargedAmount')->willReturn('0.000000');
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0', '0', '0', '0', [], 0));
        $user = (new User())->setMail('voice@synaplan.internal');
        (new \ReflectionProperty($user, 'id'))->setValue($user, 4);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $transcripts = $this->createMock(VoiceTranscriptWriter::class);
        $transcripts->expects($this->never())->method('record');
        $transcripts->expects($this->once())->method('recordTyped')->with($this->isInstanceOf(VoiceSession::class), 'What is in this file?')->willReturn($stored);
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->once())->method('findByUserAndIds')->with(4, [12])->willReturn([$file]);

        $service = new VoiceLiveDelegationService(
            $processor,
            $usage,
            $transcripts,
            $costs,
            $this->createStub(ModelConfigService::class),
            $users,
            new NullLogger(),
            typed: new VoiceLiveTypedTurn(new VoiceLiveAttachments($files, new NullLogger())),
        );
        $answer = $service->answer(
            (new VoiceSession())->setUserId(4)->setStatus('live'),
            VoiceLiveQuestion::fromBody(['question' => 'What is in this file?', 'typed' => true, 'fileIds' => [12]]),
        );

        self::assertSame('It is an invoice.', $answer['text']);
        self::assertSame(41, $answer['messageId']);
    }

    public function testASpokenQuestionNamesNoRowAndTakesNoFiles(): void
    {
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturn([
            'success' => true,
            'response' => ['content' => 'It is four.', 'usage' => [], 'metadata' => ['model_id' => 5]],
        ]);
        $usage = $this->createStub(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(true);
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0', '0', '0', '0', [], 0));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->never())->method('findByUserAndIds');

        $service = new VoiceLiveDelegationService(
            $processor,
            $usage,
            $this->createStub(VoiceTranscriptWriter::class),
            $costs,
            $this->createStub(ModelConfigService::class),
            $users,
            new NullLogger(),
            typed: new VoiceLiveTypedTurn(new VoiceLiveAttachments($files, new NullLogger())),
        );
        $answer = $service->answer(
            (new VoiceSession())->setUserId(4)->setStatus('live'),
            VoiceLiveQuestion::fromBody(['question' => 'What time is it?', 'fileIds' => [12]]),
        );

        self::assertSame('It is four.', $answer['text']);
        self::assertArrayNotHasKey('messageId', $answer);
    }

    public function testADelegatedAnswerRemembersBothModelsForTheSpokenReply(): void
    {
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturn([
            'success' => true,
            'response' => [
                'content' => 'It is four.',
                'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 7],
                'metadata' => ['provider' => 'Anthropic', 'model' => 'Claude Sonnet', 'model_id' => 5],
            ],
            'classification' => [
                'topic' => 'general',
                'language' => 'de',
                'sorting_provider' => 'Anthropic',
                'sorting_model_name' => 'Claude Sorter',
                'sorting_model_id' => 9,
                'sorting_usage' => [
                    'cost' => '0.002000',
                    'tokens' => 40,
                    'prompt_tokens' => 30,
                    'completion_tokens' => 10,
                    'price_known' => true,
                ],
            ],
        ]);
        $usage = $this->createMock(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(false);
        $usage->method('chargedAmount')->willReturn('0.030000');
        $usage->expects($this->once())->method('savePendingReply')->with(
            $this->isInstanceOf(VoiceSession::class),
            $this->callback(static function (array $pending): bool {
                $extra = $pending['usage_extra'][0] ?? null;

                return 'general' === ($pending['topic'] ?? null)
                    && 'Claude Sonnet' === ($pending['chat']['model'] ?? null)
                    && 'Claude Sorter' === ($pending['sorting']['model'] ?? null)
                    && 11 === ($pending['usage']['prompt_tokens'] ?? null)
                    && '0.030000' === ($pending['cost'] ?? null)
                    && is_array($extra)
                    && 'SORT' === ($extra['kind'] ?? null)
                    && 40 === ($extra['totalTokens'] ?? null);
            }),
        );
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0.030000', '0', '0', '0', ['price_known' => true], 11));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));
        $transcripts = $this->createStub(VoiceTranscriptWriter::class);
        $transcripts->method('record')->willReturn(null);

        $service = new VoiceLiveDelegationService($processor, $usage, $transcripts, $costs, $this->createStub(ModelConfigService::class), $users, new NullLogger());
        $answer = $service->answer((new VoiceSession())->setUserId(4)->setStatus('live'), VoiceLiveQuestion::spoken('What time is it?'));

        self::assertSame('It is four.', $answer['text']);
    }

    public function testAMadePictureIsAnnouncedAndCarriedInsteadOfTheMarker(): void
    {
        $processor = $this->createMock(MessageProcessor::class);
        $processor->expects($this->once())->method('process')->with(
            $this->isInstanceOf(Message::class),
            self::callback(static fn (array $options): bool => true === ($options['record_media_usage'] ?? false)),
        )->willReturn([
            'success' => true,
            'response' => [
                'content' => '__IMAGE_GENERATED__',
                'usage' => [],
                'metadata' => ['model_id' => 8, 'file' => ['path' => '/api/v1/files/uploads/4/fox.png', 'type' => 'image']],
            ],
        ]);
        $usage = $this->createMock(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(false);
        $usage->method('chargedAmount')->willReturn('0.000000');
        $usage->expects($this->never())->method('savePendingReply');
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0', '0', '0', '0', [], 0));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));
        $transcripts = $this->createStub(VoiceTranscriptWriter::class);
        $transcripts->method('record')->willReturn(null);
        $artifacts = $this->createMock(VoiceLiveArtifact::class);
        $artifacts->expects($this->once())->method('capture')->willReturn([
            'spoken' => 'The image is ready. You can see it in the chat now.',
            'artifact' => ['type' => 'image', 'state' => 'completed', 'messageId' => 501],
        ]);

        $service = new VoiceLiveDelegationService(
            $processor,
            $usage,
            $transcripts,
            $costs,
            $this->createStub(ModelConfigService::class),
            $users,
            new NullLogger(),
            artifacts: $artifacts,
        );
        $answer = $service->answer((new VoiceSession())->setUserId(4)->setStatus('live'), VoiceLiveQuestion::spoken('Draw a fox'));

        self::assertSame('The image is ready. You can see it in the chat now.', $answer['text']);
        self::assertSame(['type' => 'image', 'state' => 'completed', 'messageId' => 501], $answer['artifact']);
    }

    public function testAPlainDelegatedAnswerCarriesNoArtifact(): void
    {
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturn([
            'success' => true,
            'response' => ['content' => 'It is four.', 'usage' => [], 'metadata' => ['model_id' => 5]],
        ]);
        $usage = $this->createStub(VoiceLiveUsageService::class);
        $usage->method('isIncognito')->willReturn(true);
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturn(new CostResult('0', '0', '0', '0', [], 0));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));
        $artifacts = $this->createStub(VoiceLiveArtifact::class);
        $artifacts->method('capture')->willReturn(null);

        $service = new VoiceLiveDelegationService(
            $processor,
            $usage,
            $this->createStub(VoiceTranscriptWriter::class),
            $costs,
            $this->createStub(ModelConfigService::class),
            $users,
            new NullLogger(),
            artifacts: $artifacts,
        );
        $answer = $service->answer((new VoiceSession())->setUserId(4)->setStatus('live'), VoiceLiveQuestion::spoken('What time is it?'));

        self::assertSame('It is four.', $answer['text']);
        self::assertNull($answer['artifact']);
    }

    public function testCreationRequestsGoToSynaplanAndAreNeverRefused(): void
    {
        $text = (new VoiceLiveInstructions())->build((new User())->setMail('ada@synaplan.internal'), '');

        self::assertStringContainsString('a picture, a video, music, speech, or a document', $text);
        self::assertStringContainsString('Never say that you cannot make it', $text);
        self::assertStringContainsString('puts it in the chat', $text);
    }

    public function testInstructionsNameThePersonAndRefuseADirectAnswer(): void
    {
        $user = (new User())->setMail('ada@synaplan.internal');
        $text = (new VoiceLiveInstructions())->build($user, 'User: Hello');

        self::assertStringContainsString('ada@synaplan.internal', $text);
        self::assertStringContainsString('Ask Synaplan', $text);
        self::assertStringContainsString('User: Hello', $text);
        self::assertStringContainsString('language the person is speaking', $text);
        self::assertStringContainsString('English', $text);
        self::assertStringNotContainsString('Speak in en', $text);
    }

    public function testInstructionsFollowTheSpokenLanguageAndUseTheAppLanguageOnlyAsFallback(): void
    {
        $user = (new User())->setMail('ada@synaplan.internal');
        $text = (new VoiceLiveInstructions())->build($user, '', 'de');

        self::assertStringContainsString('Deutsch, wenn die Person Deutsch spricht', $text);
        self::assertStringContainsString('use German', $text);
        self::assertStringNotContainsString('Speak in de', $text);
    }

    public function testSmallTalkIsAnsweredByTheVoiceAndFactsGoToSynaplan(): void
    {
        $text = (new VoiceLiveInstructions())->build((new User())->setMail('ada@synaplan.internal'), '');

        self::assertStringContainsString('greetings, small talk', $text);
        self::assertStringContainsString('without asking Synaplan', $text);
        self::assertStringContainsString('Ask Synaplan for everything else: facts', $text);
    }
}
