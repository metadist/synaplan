<?php

declare(strict_types=1);

namespace App\Tests\Integration\Bundle;

use App\Bundle\BundleScope;
use App\Bundle\ImportOptions;
use App\Bundle\Section\CustomToolsBundleSection;
use App\Entity\CustomTool;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Tool\ToolsConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A tool saved with header lines before lists were refused still moves in a
 * bundle (#4074): the lines are written as the map a tool is created with,
 * when the bundle is written and when one written before is read.
 */
final class CustomToolsBundleHeaderLinesTest extends KernelTestCase
{
    private const URL = 'https://tools.example.com/notes';

    private EntityManagerInterface $em;
    private CustomToolsBundleSection $section;
    private int $userId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->section = self::getContainer()->get(CustomToolsBundleSection::class);

        $user = (new User())
            ->setMail('bundle-header-lines-'.bin2hex(random_bytes(6)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('bundle-header-lines')
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();
        $this->userId = (int) $user->getId();
        self::getContainer()->get(ConfigRepository::class)
            ->setValue($this->userId, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_CUSTOM_HTTP_ENABLED, '1');
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAToolStoredWithHeaderLinesIsExportedWithAMap(): void
    {
        // As the API stored it before lists were refused.
        $tool = new CustomTool($this->userId, 'crm_note', 'CRM note');
        $tool->setSpec(['method' => 'GET', 'url' => self::URL, 'headers' => ['X-Tenant: acme', 'Accept: {{input.format}}']]);
        $this->em->persist($tool);
        $this->em->flush();

        $items = $this->section->export($this->userId, BundleScope::User);

        self::assertCount(1, $items);
        self::assertSame(['X-Tenant' => 'acme', 'Accept' => '{{input.format}}'], $items[0]['spec']['headers']);
    }

    public function testABundleWrittenWithHeaderLinesIsImported(): void
    {
        $result = $this->section->apply(
            [$this->item('crm_note', ['X-Tenant: acme', 'Accept: application/json', 'Accept: text/plain'])],
            $this->userId,
            new ImportOptions(),
        );

        self::assertSame(['crm_note'], $result->created);
        self::assertSame([], $result->failed);
        $tool = $this->em->getRepository(CustomTool::class)->findOneBy(['ownerId' => $this->userId, 'name' => 'crm_note']);
        self::assertInstanceOf(CustomTool::class, $tool);
        self::assertSame(['X-Tenant' => 'acme', 'Accept' => 'application/json, text/plain'], $tool->getSpec()['headers']);
    }

    public function testALineThatOnlyARequestCanFillIsRefusedWithTheReason(): void
    {
        $result = $this->section->apply(
            [$this->item('crm_note', ['{{input.name}}: acme'])],
            $this->userId,
            new ImportOptions(),
        );

        self::assertSame([], $result->created);
        self::assertSame([['key' => 'crm_note', 'reason' => '"headers" must be a map of names to values']], $result->failed);
    }

    /**
     * @param list<string> $headers
     *
     * @return array<string, mixed>
     */
    private function item(string $name, array $headers): array
    {
        return [
            'key' => $name,
            'name' => $name,
            'title' => 'CRM note',
            'description' => null,
            'type' => 'http',
            'sideEffect' => 'read',
            'spec' => ['method' => 'GET', 'url' => self::URL, 'headers' => $headers],
            'inputSchema' => null,
            'sourceRef' => null,
            'enabled' => true,
        ];
    }
}
