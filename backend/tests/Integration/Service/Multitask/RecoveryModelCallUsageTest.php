<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Multitask;

use App\AI\Pipeline\UsageHookConfig;
use App\AI\Pipeline\UsageHookMode;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Multitask\Execution\Recovery\RecoveryModelCall;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * One recovery call through the real facade, pipeline and usage meters. The
 * tokens belong on one usage row, whichever side writes it.
 */
final class RecoveryModelCallUsageTest extends KernelTestCase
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
        UsageHookConfig::setModeOverride(null);
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    #[DataProvider('modes')]
    public function testARecoveryCallIsBookedOnce(UsageHookMode $mode): void
    {
        UsageHookConfig::setModeOverride($mode);
        $user = $this->user();
        $model = $this->model();
        $config = static::getContainer()->get(ConfigRepository::class);
        \assert($config instanceof ConfigRepository);
        $config->setValue((int) $user->getId(), 'DEFAULTMODEL', 'TOOLS', (string) $model->getId());
        $recovery = static::getContainer()->get(RecoveryModelCall::class);
        \assert($recovery instanceof RecoveryModelCall);

        $recovery->json('tools:mcp_argument_repair', ['TOOLS'], '{"tool":"search","error":"query is required"}', (int) $user->getId(), 300);

        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT BACTION, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCOST FROM BUSELOG WHERE BUSERID = :user ORDER BY BID',
            ['user' => $user->getId()],
        );
        self::assertSame(['PLANNING'], array_column($rows, 'BACTION'), (string) json_encode($rows));
        self::assertGreaterThan(0, (int) $rows[0]['BPROMPT_TOKENS']);
        self::assertGreaterThan(0.0, (float) $rows[0]['BCOST']);
    }

    /**
     * @return iterable<string, array{0: UsageHookMode}>
     */
    public static function modes(): iterable
    {
        foreach (UsageHookMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    private function user(): User
    {
        $user = (new User())
            ->setMail('recovery-call-'.uniqid('', true).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('recovery-call-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function model(): Model
    {
        $model = (new Model())
            ->setService('test')
            ->setName('Priced recovery model')
            ->setTag('chat')
            ->setProviderId('recovery-model-'.uniqid())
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
