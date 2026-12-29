<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\AI\Credential\ProviderKeyStore;
use App\Entity\Message;
use App\Entity\Model;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Exception\VoiceLiveRejectedException;
use App\Module\Sidecar\LiveVoiceModule;
use App\Repository\ConfigRepository;
use App\Repository\MessageRepository;
use App\Repository\ModelRepository;
use App\Repository\SearchResultRepository;
use App\Repository\UserRepository;
use App\Repository\VoiceSessionRepository;
use App\Service\Auth\ProviderDiagnosticsAccess;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\File\DataUrlFixer;
use App\Service\Infrastructure\RedisService;
use App\Service\Message\MessageApiFormatter;
use App\Service\RateLimitService;
use App\Service\Voice\VoiceLiveCompatibleEndpoint;
use App\Service\Voice\VoiceLiveConcurrency;
use App\Service\Voice\VoiceLiveDecision;
use App\Service\Voice\VoiceLiveDelegationService;
use App\Service\Voice\VoiceLiveInstructions;
use App\Service\Voice\VoiceLiveSessionService;
use App\Service\Voice\VoiceLiveSocketUrl;
use App\Service\Voice\VoiceLiveTicketService;
use App\Service\Voice\VoiceLiveUsageService;
use App\Service\Voice\VoiceTranscriptWriter;
use App\Tests\Support\CatalogKeyModels;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

final class VoiceLiveSessionServiceTest extends TestCase
{
    public function testAUsageTickOnAnEndedSessionTellsTheGatewayToStop(): void
    {
        $session = $this->session(client: 'web')->setStatus('ended')->setEndReason('admin_disabled');
        $usage = $this->createMock(VoiceLiveUsageService::class);
        $usage->expects(self::never())->method('tick');

        $result = $this->service($session, usage: $usage)->applyUsage(5, ['meter' => ['seconds' => 30]]);

        self::assertSame('stop', $result['action']);
        self::assertSame('admin_disabled', $result['reason']);
        self::assertSame(0, $result['allowedSeconds']);
    }

    public function testAUsageTickOnAnUnknownSessionIsNotFound(): void
    {
        $this->expectException(VoiceLiveRejectedException::class);

        $this->service(null)->applyUsage(5, []);
    }

    public function testOnlyACarPlaySessionCanResumeWithAFreshTicket(): void
    {
        $tickets = $this->createMock(VoiceLiveTicketService::class);
        $tickets->expects(self::never())->method('mint');

        try {
            $this->service($this->session(client: 'web'), tickets: $tickets)
                ->resumeTicket($this->user(), 5, Request::create('/'));
            self::fail('A web session must not get a resume ticket.');
        } catch (VoiceLiveRejectedException $e) {
            self::assertSame(404, $e->statusCode());
        }
    }

    public function testACarPlaySessionGetsAFreshTicketForTheSameSession(): void
    {
        $tickets = $this->createMock(VoiceLiveTicketService::class);
        $tickets->expects(self::once())->method('mint')->with(3, 5)->willReturn('a.b.c');
        $redis = $this->createStub(RedisService::class);
        $redis->method('increment')->willReturn(1);

        $result = $this->service($this->session(client: 'carplay'), tickets: $tickets, redis: $redis)
            ->resumeTicket($this->user(), 5, Request::create('https://synaplan.test/'));

        self::assertSame(5, $result['sessionId']);
        self::assertSame('wss://synaplan.test/voice/ws?ticket=a.b.c', $result['wsUrl']);
    }

    public function testTheOptionsDefaultFollowsTheModelIdSavedOnTheModelsPage(): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnMap([
            [3, 'DEFAULTMODEL', 'VOICE_LIVE', '390'],
            [0, 'DEFAULTMODEL', 'VOICE_LIVE', '389'],
        ]);

        $options = $this->service(null, models: $this->voiceModels(), config: $config)->options($this->user());

        self::assertSame(390, $options['defaultModelId']);
        self::assertArrayHasKey('priceIn', $options['models'][0]);
        self::assertArrayHasKey('priceKnown', $options['models'][0]);
    }

    public function testTheOptionsDefaultFallsBackToTheInstanceModel(): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnMap([
            [3, 'DEFAULTMODEL', 'VOICE_LIVE', null],
            [0, 'DEFAULTMODEL', 'VOICE_LIVE', '390'],
        ]);

        $options = $this->service(null, models: $this->voiceModels(), config: $config)->options($this->user());

        self::assertSame(390, $options['defaultModelId']);
    }

    /** The open conversation shows what the reply cost, to the person who speaks and to nobody else. */
    public function testTheDetailsOfAReplyNameTheCostsOfTheSpeakerOnly(): void
    {
        foreach ([3 => '0.041000', 4 => null] as $askedBy => $cost) {
            $reply = (new Message())->setUserId(3)->setAuthorId($askedBy)->setDirection('OUT')->setText('Two metres.');
            (new \ReflectionProperty(Message::class, 'id'))->setValue($reply, 31);
            $reply->setMeta('ai_chat_usage', '{"total_tokens":4711}')
                ->setMeta('ai_chat_cost', '0.041000')
                ->setMeta('ai_usage_extra', '[{"kind":"LIVE","totalTokens":9,"cost":"0.001100"}]');
            $transcripts = $this->createStub(VoiceTranscriptWriter::class);
            $transcripts->method('attributeVoice')->willReturn($reply);
            $transcripts->method('record')->willReturn($reply);
            $usage = $this->createStub(VoiceLiveUsageService::class);
            $usage->method('tick')->willReturn(new VoiceLiveDecision('continue', 60, 'ok'));
            $service = $this->service($this->session(client: 'web'), usage: $usage, transcripts: $transcripts, formatter: new MessageApiFormatter(
                $this->createStub(SearchResultRepository::class),
                $this->createStub(DataUrlFixer::class),
                $this->createStub(ProviderDiagnosticsAccess::class),
            ));

            foreach ([$service->applyUsage(5, []), $service->recordTranscript(5, ['turns' => [['role' => 'assistant', 'text' => 'Two metres.']]])] as $result) {
                self::assertSame($cost, $result['details']['usage']['cost'] ?? null);
                self::assertSame(null === $cost ? null : '0.001100', $result['details']['usageExtra'][0]['cost'] ?? null);
            }
        }
    }

    private function voiceModels(): ModelRepository
    {
        $rows = [];
        foreach ([389 => 'OpenAI', 390 => 'Google'] as $id => $service) {
            $model = (new Model())->setService($service)->setName('Live '.$id)->setTag('voice2voice')->setActive(1);
            (new \ReflectionProperty(Model::class, 'id'))->setValue($model, $id);
            $rows[] = $model;
        }
        $models = CatalogKeyModels::storedReferences($this->createStub(ModelRepository::class));
        $models->method('findActiveByTag')->willReturn($rows);

        return $models;
    }

    private function session(string $client): VoiceSession
    {
        $session = (new VoiceSession())
            ->setUserId(3)
            ->setModelId(9)
            ->setProvider('openai')
            ->setStatus('live')
            ->setClient($client);
        (new \ReflectionProperty(VoiceSession::class, 'id'))->setValue($session, 5);

        return $session;
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(3);

        return $user;
    }

    private function service(
        ?VoiceSession $session,
        ?VoiceLiveUsageService $usage = null,
        ?VoiceLiveTicketService $tickets = null,
        ?RedisService $redis = null,
        ?ModelRepository $models = null,
        ?ConfigRepository $config = null,
        ?VoiceTranscriptWriter $transcripts = null,
        ?MessageApiFormatter $formatter = null,
    ): VoiceLiveSessionService {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('find')->willReturn($session);
        $keys = $this->createStub(ProviderKeyStore::class);
        $keys->method('getStatus')->willReturn(['configured' => true, 'source' => 'env', 'origin' => null, 'maskedKey' => '', 'hasSecret' => false]);

        return new VoiceLiveSessionService(
            $this->createStub(LiveVoiceModule::class),
            $usage ?? $this->createStub(VoiceLiveUsageService::class),
            $tickets ?? $this->createStub(VoiceLiveTicketService::class),
            $this->createStub(VoiceLiveConcurrency::class),
            $this->createStub(VoiceLiveDelegationService::class),
            $transcripts ?? $this->createStub(VoiceTranscriptWriter::class),
            new VoiceLiveInstructions(),
            $models ?? CatalogKeyModels::storedReferences($this->createStub(ModelRepository::class)),
            $keys,
            $config ?? $this->createStub(ConfigRepository::class),
            $this->createStub(MessageRepository::class),
            $this->createStub(VoiceSessionRepository::class),
            $this->createStub(UserRepository::class),
            $this->createStub(RateLimitService::class),
            $this->createStub(PremiumFeatureGate::class),
            $em,
            $redis ?? $this->createStub(RedisService::class),
            new NullLogger(),
            new VoiceLiveSocketUrl('/voice/ws', ''),
            $this->createStub(VoiceLiveCompatibleEndpoint::class),
            $formatter ?? $this->createStub(MessageApiFormatter::class),
        );
    }
}
