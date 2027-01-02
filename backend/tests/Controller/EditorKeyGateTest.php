<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Security\ApiKeyScope;
use App\Security\EditorKeyGate;
use App\Service\Office\Assistant\EditorAssistantSession;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The key of the office editor sits in an editor that is already open. It is
 * answered while the assistant is switched on and its owner has a document
 * open, and refused from the moment one of the two ends.
 */
final class EditorKeyGateTest extends WebTestCase
{
    private const SWITCH = 'FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string|false $switchBefore;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->switchBefore = getenv(self::SWITCH);
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        $this->pin(false === $this->switchBefore ? null : $this->switchBefore);
        parent::tearDown();
    }

    public function testSwitchingTheAssistantOffStopsAKeyThatIsAlreadyOut(): void
    {
        $owner = $this->user('editor-key-gate-switch@synaplan.internal');
        $secret = $this->editorKeyOf($owner);
        static::getContainer()->get(EditorAssistantSession::class)->keepOpen((int) $owner->getId());

        $this->pin('true');
        self::assertSame(Response::HTTP_OK, $this->askForModels($secret), (string) $this->client->getResponse()->getContent());

        $this->pin('false');
        self::assertSame(Response::HTTP_FORBIDDEN, $this->askForModels($secret));
        self::assertSame(EditorKeyGate::CODE, $this->errorCode());

        $this->pin('true');
        self::assertSame(Response::HTTP_OK, $this->askForModels($secret), 'the key itself was never taken away');
    }

    public function testTheKeyIsRefusedWhileItsOwnerHasNoDocumentOpen(): void
    {
        $this->pin('true');
        $editing = $this->user('editor-key-gate-editing@synaplan.internal');
        $away = $this->user('editor-key-gate-away@synaplan.internal');
        static::getContainer()->get(EditorAssistantSession::class)->keepOpen((int) $editing->getId());

        self::assertSame(Response::HTTP_FORBIDDEN, $this->askForModels($this->editorKeyOf($away)));
        self::assertSame(EditorKeyGate::CODE, $this->errorCode());
        self::assertSame(Response::HTTP_OK, $this->askForModels($this->editorKeyOf($editing)), (string) $this->client->getResponse()->getContent());
    }

    private function askForModels(string $secret): int
    {
        $this->client->request('GET', '/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);

        return $this->client->getResponse()->getStatusCode();
    }

    private function errorCode(): ?string
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) ? ($decoded['error']['code'] ?? null) : null;
    }

    private function pin(?string $value): void
    {
        if (null === $value) {
            putenv(self::SWITCH);
            unset($_ENV[self::SWITCH], $_SERVER[self::SWITCH]);

            return;
        }
        putenv(self::SWITCH.'='.$value);
        $_ENV[self::SWITCH] = $value;
        $_SERVER[self::SWITCH] = $value;
    }

    private function user(string $email): User
    {
        $existing = $this->em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if ($existing instanceof User) {
            return $existing;
        }
        $user = (new User())
            ->setMail($email)
            ->setType('WEB')
            ->setProviderId('editor-key-gate-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function editorKeyOf(User $owner): string
    {
        $secret = 'sk_'.bin2hex(random_bytes(20));
        $key = (new ApiKey())
            ->setOwner($owner)
            ->setKey($secret)
            ->setStatus('active')
            ->setName('Collabora editor')
            ->setScopes([ApiKeyScope::OFFICE_ASSISTANT]);
        $this->em->persist($key);
        $this->em->flush();

        return $secret;
    }
}
