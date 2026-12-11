<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API page lists the ids a key gets from `GET /v1/models`, so a person
 * can copy the `model` value into a client that does not fetch the list.
 */
final class ApiModelIdControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $owner;
    private string $key;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();

        $this->owner = (new User())
            ->setMail('model-ids-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('model-ids-'.uniqid())
            ->setUserLevel('PRO');
        $this->owner->setCreated(date('YmdHis'));
        $this->owner->setEmailVerified(true);
        $this->em->persist($this->owner);
        // The key copies the owner's id, so the owner needs one first.
        $this->em->flush();

        $this->key = 'sk_'.bin2hex(random_bytes(20));
        $this->em->persist((new ApiKey())
            ->setOwner($this->owner)
            ->setKey($this->key)
            ->setStatus('active')
            ->setName('Model ids test key')
            ->setScopes(['api']));
        $this->em->flush();
    }

    public function testThePageListsTheIdsAKeyGetsFromV1ModelsWithTheirFacts(): void
    {
        $chat = $this->createModel('chat', ['features' => ['reasoning', 'vision'], 'meta' => ['context_window' => 131072]]);
        $embedding = $this->createModel('vectorize', ['features' => ['vision']]);
        $this->allowOnly($chat, $embedding);

        $this->client->request('GET', '/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->key]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $listed = array_column($this->json()['data'], 'id');

        $this->authenticateClient($this->client, $this->owner);
        $this->client->request('GET', '/api/v1/apikeys/models');
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        /** @var array{models: list<array<string, mixed>>, assistants: list<array{id: string, name: string}>} $page */
        $page = $this->json();

        self::assertSame($listed, [...array_column($page['models'], 'id'), ...array_column($page['assistants'], 'id')]);
        $rows = array_column($page['models'], null, 'id');
        self::assertSame([
            'id' => $chat->getProviderId(),
            'kind' => 'chat',
            'name' => $chat->getName(),
            'provider' => 'test',
            'contextWindow' => 131072,
            'reasoning' => true,
            'vision' => true,
            'tools' => false,
        ], $rows[$chat->getProviderId()]);
        self::assertSame('embedding', $rows[$embedding->getProviderId()]['kind']);
        self::assertNull($rows[$embedding->getProviderId()]['contextWindow']);
        self::assertFalse($rows[$embedding->getProviderId()]['vision'], 'Only a chat model reads images on /v1/chat/completions.');
    }

    public function testTheProviderShownForASharedIdIsTheOneThatAnswers(): void
    {
        $sharedId = 'model-ids-shared-'.bin2hex(random_bytes(4));
        $first = $this->createModel('chat', [], 'tiea', $sharedId);
        $second = $this->createModel('chat', [], 'tieb', $sharedId);
        $this->allowOnly($first, $second);

        $this->authenticateClient($this->client, $this->owner);
        $this->client->request('GET', '/api/v1/apikeys/models');
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        /** @var array{models: list<array{id: string, provider: string}>} $page */
        $page = $this->json();

        $shown = array_values(array_filter($page['models'], static fn (array $row): bool => $sharedId === $row['id']));
        self::assertCount(1, $shown, 'One row per id, as in GET /v1/models.');
        $answering = static::getContainer()->get(ModelRepository::class)->findActiveByTagAndIdentity('chat', $sharedId);
        self::assertSame($first->getId(), $answering?->getId());
        self::assertSame($first->getService(), $shown[0]['provider']);
    }

    public function testAKeyCannotReadThePageList(): void
    {
        $this->client->request('GET', '/api/v1/apikeys/models', server: ['HTTP_X_API_KEY' => $this->key]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testASignedOutVisitorIsTurnedAway(): void
    {
        $this->client->request('GET', '/api/v1/apikeys/models');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function allowOnly(Model ...$models): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(
            (int) $this->owner->getId(),
            'MODELS',
            'ALLOWED',
            (string) json_encode(array_map(
                static fn (Model $model): string => $model->getService().':'.$model->getProviderId().':'.$model->getTag(),
                $models,
            )),
        );
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $json
     */
    private function createModel(string $tag, array $json, string $service = 'test', ?string $providerId = null): Model
    {
        $model = (new Model())
            ->setService($service)
            ->setName('Model ids '.$tag)
            ->setTag($tag)
            ->setSelectable(1)
            ->setActive(1)
            ->setProviderId($providerId ?? 'model-ids-'.$tag.'-'.bin2hex(random_bytes(4)))
            ->setQuality(9.0)
            ->setPriceIn(0)
            ->setPriceOut(0)
            ->setJson($json);
        $this->em->persist($model);
        $this->em->flush();

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, 'Response was not JSON: '.$this->client->getResponse()->getContent());

        return $decoded;
    }
}
