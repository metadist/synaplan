<?php

declare(strict_types=1);

namespace App\Tests\Service\Voice;

use App\Entity\Model;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Repository\ConfigRepository;
use App\Service\RateLimitService;
use App\Service\Voice\VoiceLiveDelegationService;
use App\Service\Voice\VoiceLiveMeter;
use App\Service\Voice\VoiceLiveQuestion;
use App\Service\Voice\VoiceLiveUsageService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * One delegated question through the real chat pipeline: the tokens the
 * handlers report have to arrive on the live-voice usage row, once.
 */
final class VoiceLiveAnswerBillingTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    public function testASpokenAnswerIsBilledOnTheVoiceRow(): void
    {
        $user = $this->user();
        $row = $this->row($this->askInCall($user, zeroCost: false));
        $meta = json_decode((string) $row['BMETADATA'], true);
        self::assertIsArray($meta);

        $prompt = (int) $meta['answer_prompt_tokens'];
        $completion = (int) $meta['answer_completion_tokens'];
        self::assertSame(1, $meta['answer_count']);
        self::assertGreaterThan(0, $prompt);
        self::assertGreaterThan(0, $completion);
        self::assertSame($prompt, (int) $row['BPROMPT_TOKENS']);
        self::assertSame($completion, (int) $row['BCOMPLETION_TOKENS']);

        $cost = number_format(($prompt * 4.0 + $completion * 20.0) / 1_000_000, 6, '.', '');
        self::assertSame($cost, $meta['answer_cost']);
        self::assertSame($cost, $row['BCOST']);
        self::assertSame($prompt, $meta['pending_reply']['usage']['prompt_tokens']);
        self::assertSame($completion, $meta['pending_reply']['usage']['completion_tokens']);
        $limits = static::getContainer()->get(RateLimitService::class);
        \assert($limits instanceof RateLimitService);
        $charged = (float) $cost * (1.0 + $limits->getMarkupPercent() / 100.0);
        self::assertSame(number_format($charged, 6, '.', ''), $meta['pending_reply']['cost']);

        $alsoBilled = (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM BUSELOG WHERE BUSERID = :user AND BACTION IN ('AI_CALL', 'MESSAGES')",
            ['user' => $user->getId()],
        );
        self::assertSame(0, $alsoBilled);
    }

    public function testTheAnswerStaysOnTheRowWhenTheCallGoesOnAndEnds(): void
    {
        $session = $this->askInCall($this->user(), zeroCost: false);
        $before = $this->row($session);
        $usage = static::getContainer()->get(VoiceLiveUsageService::class);
        \assert($usage instanceof VoiceLiveUsageService);

        $usage->tick($session, new VoiceLiveMeter(seconds: 15));
        $usage->close($session, 'user_end', new VoiceLiveMeter(seconds: 30));

        $after = $this->row($session);
        $meta = json_decode((string) $after['BMETADATA'], true);
        self::assertIsArray($meta);
        self::assertGreaterThan(0.0, (float) $before['BCOST']);
        self::assertSame($before['BCOST'], $meta['answer_cost']);
        self::assertSame(number_format((float) $meta['voice_cost'] + (float) $meta['answer_cost'], 6, '.', ''), $after['BCOST']);
        self::assertSame($before['BPROMPT_TOKENS'], $after['BPROMPT_TOKENS']);
        self::assertSame($before['BCOMPLETION_TOKENS'], $after['BCOMPLETION_TOKENS']);
    }

    public function testAZeroCostCallStaysFree(): void
    {
        $row = $this->row($this->askInCall($this->user(), zeroCost: true));
        $meta = json_decode((string) $row['BMETADATA'], true);
        self::assertIsArray($meta);

        self::assertGreaterThan(0, $meta['answer_completion_tokens']);
        self::assertSame('0.000000', $row['BCOST']);
        self::assertSame('0.000000', $meta['pending_reply']['cost']);
    }

    private function askInCall(User $user, bool $zeroCost): VoiceSession
    {
        $chat = $this->model('chat', 'test-model', 'Priced answer model');
        $live = $this->model('voice2voice', 'live-test-'.uniqid(), 'Live test model');
        $config = static::getContainer()->get(ConfigRepository::class);
        \assert($config instanceof ConfigRepository);
        $config->setValue((int) $user->getId(), 'DEFAULTMODEL', 'CHAT', (string) $chat->getId());

        $usage = static::getContainer()->get(VoiceLiveUsageService::class);
        \assert($usage instanceof VoiceLiveUsageService);
        $delegation = static::getContainer()->get(VoiceLiveDelegationService::class);
        \assert($delegation instanceof VoiceLiveDelegationService);

        $session = $usage->open($user, $live, null, 'web', $zeroCost);
        $answer = $delegation->answer($session, VoiceLiveQuestion::spoken('Tell me one fact about bridges.'));
        self::assertNotSame('', $answer['text']);

        return $session;
    }

    /**
     * @return array<string, mixed> the usage row of the call
     */
    private function row(VoiceSession $session): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT BCOST, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BMETADATA FROM BUSELOG WHERE BID = :id',
            ['id' => $session->getUseLogId()],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function user(): User
    {
        $user = (new User())
            ->setMail('live-voice-answer-'.uniqid('', true).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('live-voice-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function model(string $tag, string $providerId, string $name): Model
    {
        $model = (new Model())
            ->setService('test')
            ->setName($name)
            ->setTag($tag)
            ->setProviderId($providerId)
            ->setPriceIn(4.0)
            ->setInUnit('per1M')
            ->setPriceOut(20.0)
            ->setOutUnit('per1M')
            ->setQuality(1)
            ->setRating(1)
            ->setSelectable(1)
            ->setActive(1)
            ->setJson([]);
        $this->em->persist($model);
        $this->em->flush();

        return $model;
    }
}
