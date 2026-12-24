<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AiLiteracyControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private User $admin;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->admin = (new User())
            ->setMail('ai-literacy-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('ai-literacy-'.uniqid())
            ->setUserLevel('ADMIN');
        $this->admin->setCreated(date('YmdHis'));
        $this->admin->setEmailVerified(true);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($this->admin);
        $em->flush();
        $this->authenticateClient($this->client, $this->admin);
    }

    public function testUsersIsAMapWithAndWithoutIds(): void
    {
        $id = (int) $this->admin->getId();

        self::assertSame('{}', $this->usersJson('/api/v1/admin/ai-literacy'));
        self::assertSame(sprintf('{"%d":false}', $id), $this->usersJson('/api/v1/admin/ai-literacy?ids='.$id));
    }

    /**
     * "users" exactly as encoded, so [] and {} stay apart.
     */
    private function usersJson(string $uri): string
    {
        $this->client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);

        return json_encode($body->users, JSON_THROW_ON_ERROR);
    }
}
