<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The group allow-list and the model catalog decide which model an API key
 * may name, on every public route, through the real kernel.
 */
final class OpenAIGatewayModelPolicyTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $key;
    private int $userId;
    private Model $allowedChat;
    private Model $blockedChat;
    private Model $blockedEmbedding;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();

        $user = (new User())
            ->setMail('gateway-policy-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('gateway-policy-'.uniqid())
            ->setUserLevel('BUSINESS');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();
        $this->userId = (int) $user->getId();

        $this->key = 'sk_'.bin2hex(random_bytes(20));
        $this->em->persist((new ApiKey())
            ->setOwner($user)
            ->setKey($this->key)
            ->setStatus('active')
            ->setName('Gateway policy test key')
            ->setScopes(['api']));

        $this->allowedChat = $this->createModel('chat');
        $this->blockedChat = $this->createModel('chat');
        $this->blockedEmbedding = $this->createModel('vectorize');
        $allowedEmbedding = $this->createModel('vectorize');

        static::getContainer()->get(ConfigRepository::class)->setValue(
            (int) $user->getId(),
            'MODELS',
            'ALLOWED',
            (string) json_encode([
                'test:'.$this->allowedChat->getProviderId().':chat',
                'test:'.$allowedEmbedding->getProviderId().':vectorize',
            ]),
        );
        $this->em->flush();
    }

    public function testChatRefusesAModelOutsideTheAllowList(): void
    {
        $body = $this->post('/v1/chat/completions', [
            'model' => $this->blockedChat->getProviderId(),
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_allowed', $body['error']['code']);
        self::assertSame('model', $body['error']['param']);
    }

    public function testChatAnswersAnUnknownModelWith404InsteadOfTheDefault(): void
    {
        $body = $this->post('/v1/chat/completions', [
            'model' => 'no-such-model-'.bin2hex(random_bytes(3)),
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        self::assertSame('model_not_found', $body['error']['code']);
        self::assertSame('model', $body['error']['param']);
    }

    public function testChatRefusesAnEmbeddingModel(): void
    {
        $this->post('/v1/chat/completions', [
            'model' => $this->blockedEmbedding->getProviderId(),
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
    }

    public function testEmbeddingsRefuseAModelOutsideTheAllowList(): void
    {
        $body = $this->post('/v1/embeddings', ['model' => $this->blockedEmbedding->getProviderId(), 'input' => 'x']);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('model_not_allowed', $body['error']['code']);
    }

    public function testMessagesRefuseAModelOutsideTheAllowList(): void
    {
        static::getContainer()->get(ConfigRepository::class)
            ->setValue($this->userId, MessagesGatewayConfig::CONFIG_GROUP, MessagesGatewayConfig::KEY_ENABLED, '1');

        $body = $this->post('/v1/messages', [
            'model' => $this->blockedChat->getProviderId(),
            'max_tokens' => 16,
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->httpStatus());
        self::assertSame('permission_error', $body['error']['type']);
        self::assertStringContainsString('is not allowed for this account', $body['error']['message']);
    }

    public function testModelsListsOnlyAllowedModelsWithTheirKind(): void
    {
        $this->client->request('GET', '/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->key]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);

        $kinds = array_column($body['data'], 'synaplan:kind', 'id');
        self::assertSame('chat', $kinds[$this->allowedChat->getProviderId()] ?? null);
        self::assertArrayNotHasKey($this->blockedChat->getProviderId(), $kinds);
        self::assertArrayNotHasKey($this->blockedEmbedding->getProviderId(), $kinds);
        $ids = array_column($body['data'], 'id');
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        $this->client->request('POST', $path, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->key,
            'CONTENT_TYPE' => 'application/json',
        ], content: (string) json_encode($payload));

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, 'Response was not JSON: '.$this->client->getResponse()->getContent());

        return $decoded;
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    private function createModel(string $tag): Model
    {
        $model = (new Model())
            ->setService('test')
            ->setName('Policy '.$tag)
            ->setTag($tag)
            ->setSelectable(1)
            ->setActive(1)
            ->setProviderId('policy-'.$tag.'-'.bin2hex(random_bytes(4)))
            ->setPriceIn(0)
            ->setPriceOut(0);
        $this->em->persist($model);
        $this->em->flush();

        return $model;
    }
}
