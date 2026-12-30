<?php

declare(strict_types=1);

namespace App\Tests\Trait;

use App\Entity\Chat;
use App\Entity\Group;
use App\Entity\GroupMember;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\Share;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\MessageRepository;
use App\Service\Chat\Run\ChatRunBuffer;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Iam\IamConfig;
use App\Service\Iam\ShareService;
use App\Service\Infrastructure\RedisService;
use App\Service\Message\MessageProcessor;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A project chat several people write in. The shares are written straight
 * into the test database, the model is scripted, and the record of a running
 * answer lives in the memory of the test, because Redis is never reached.
 */
trait SharedChatFixturesTrait
{
    use ProjectFixturesTrait;

    /** @var list<array{message: int, person: int, text: string, options: array<string, mixed>}> what the model was asked, in order */
    private array $asked = [];

    /** @var (\Closure(Message): void)|null runs while an answer is being written, for a test that says so after its set-up */
    private ?\Closure $meanwhile = null;

    /** Runs in the moment in which an answer is noted as being written; nothing of its turn is stored yet. */
    private ?\Closure $whenNoted = null;

    /** Sharing in the whole installation, and writing together in project chats. */
    private function switchSharing(bool $sharing = true, bool $writingTogether = true): void
    {
        $config = static::getContainer()->get(ConfigRepository::class);
        foreach ([IamConfig::KEY_GROUPS_ENABLED, IamConfig::KEY_SHARING_ENABLED, IamConfig::KEY_USER_SEARCH_ENABLED] as $key) {
            $config->setValue(0, IamConfig::CONFIG_GROUP, $key, $sharing ? '1' : '0');
        }
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_EVERYONE_SHARES, IamConfig::EVERYONE_SHARES_ANY_OWNER);
        $config->setValue(0, 'PROJECTS', 'SHARING_ENABLED', $writingTogether ? '1' : '0');
        $this->entityManager()->flush();
    }

    private function newPerson(string $name): User
    {
        $user = $this->newUser(strtolower(strtok($name, ' ') ?: 'person'));
        $user->setUserDetails(['full_name' => $name]);
        $this->entityManager()->flush();

        return $user;
    }

    private function newGroup(User ...$members): Group
    {
        $group = (new Group())->setName('Builders')->setSlug('builders-'.uniqid());
        $this->entityManager()->persist($group);
        $this->entityManager()->flush();
        foreach ($members as $member) {
            $this->entityManager()->persist(new GroupMember((int) $group->getId(), (int) $member->getId()));
        }
        $this->entityManager()->flush();

        return $group;
    }

    /** The share as the dialog stores it. A second call changes the level, null takes the share back. */
    private function shareChat(Chat $chat, User|Group $with, ?string $level = 'edit'): void
    {
        $type = $with instanceof User ? Share::SUBJECT_USER : Share::SUBJECT_GROUP;
        $key = ['resourceKind' => 'conversation', 'resourceId' => (string) $chat->getId(), 'subjectType' => $type, 'subjectId' => (int) $with->getId()];
        $share = $this->entityManager()->getRepository(Share::class)->findOneBy($key);
        if (null === $level) {
            if ($share instanceof Share) {
                $this->entityManager()->remove($share);
            }
        } else {
            $share ??= (new Share())
                ->setResourceKind($key['resourceKind'])
                ->setResourceId($key['resourceId'])
                ->setSubjectType($type)
                ->setSubjectId($key['subjectId'])
                ->setGrantedBy($chat->getUserId());
            $this->entityManager()->persist($share->setPermission($level));
        }
        $this->entityManager()->flush();
    }

    /** Invites into a project, or takes out of it, through the service behind the dialog. */
    private function shareProject(Project|string $project, User $owner, User|Group $with, bool $in = true): void
    {
        $uuid = $project instanceof Project ? $project->getUuid() : $project;
        $type = $with instanceof User ? Share::SUBJECT_USER : Share::SUBJECT_GROUP;
        $shares = static::getContainer()->get(ShareService::class);
        $in
            ? $shares->grant($owner, 'project', $uuid, $type, (int) $with->getId(), 'edit')
            : $shares->revoke($owner, 'project', $uuid, $type, (int) $with->getId());
    }

    /** What the share of this person or group says now; null when there is none. */
    private function levelOf(Chat $chat, User|Group $with): ?string
    {
        $level = $this->entityManager()->getConnection()->fetchOne(
            'SELECT BPERMISSION FROM BSHARES WHERE BRESOURCEKIND = \'conversation\' AND BRESOURCEID = ? AND BSUBJECTTYPE = ? AND BSUBJECTID = ?',
            [(string) $chat->getId(), $with instanceof User ? Share::SUBJECT_USER : Share::SUBJECT_GROUP, $with->getId()],
        );

        return false === $level ? null : (string) $level;
    }

    /** A message that is already in the chat; the owner of the chat wrote it unless `$author` says otherwise. */
    private function said(Chat $chat, string $text, ?User $author = null, string $direction = 'IN', int $secondsAgo = 60, ?int $track = null): Message
    {
        $time = time() - $secondsAgo;
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setAuthorId(null === $author ? null : (int) $author->getId())
            // A second request leaves the entities of the test behind.
            ->setChat($this->entityManager()->contains($chat) ? $chat : $this->entityManager()->getReference(Chat::class, (int) $chat->getId()))
            ->setTrackingId($track ?? random_int(1, 2_000_000_000))
            ->setProviderIndex('WEB')
            ->setUnixTimestamp($time)
            ->setDateTime(date('YmdHis', $time))
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText($text)
            ->setDirection($direction)
            ->setStatus('complete');
        $this->entityManager()->persist($message);
        $this->entityManager()->flush();

        return $message;
    }

    /**
     * Every turn gets the same answer.
     *
     * @param (\Closure(Message): void)|null $meanwhile runs while an answer is being written
     */
    private function scriptTheModel(?\Closure $meanwhile = null): void
    {
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('processStream')->willReturnCallback(function (Message $message, callable $stream, ?callable $status = null, array $options = []) use ($meanwhile): array {
            $this->asked[] = ['message' => (int) $message->getId(), 'person' => Message::personOf($message), 'text' => $message->getText(), 'options' => $options];
            $stream('Two metres.');
            ($meanwhile ?? $this->meanwhile)?->__invoke($message);

            return [
                'success' => true,
                'classification' => ['topic' => 'general', 'language' => 'en', 'intent' => 'chat'],
                'response' => ['content' => 'Two metres.', 'metadata' => ['provider' => 'test', 'model' => 'test-model']],
            ];
        });
        // A model that cannot stream.
        $processor->method('process')->willThrowException(new \RuntimeException('The provider is away'));
        static::getContainer()->set(MessageProcessor::class, $processor);
    }

    /** The real record of running answers, over keys in the memory of the test. */
    private function rememberRunningAnswers(): ChatRunService
    {
        $running = new ChatRunService(
            new ChatRunBuffer($this->memoryRedis()),
            new NullLogger(),
            static::getContainer()->get(MessageRepository::class),
        );
        static::getContainer()->set(ChatRunService::class, $running);

        return $running;
    }

    private function memoryRedis(): RedisService
    {
        /** @var array<string, string> $values */
        $values = [];
        /** @var array<string, array<string, float>> $sorted */
        $sorted = [];
        /** @var array<string, array<string, true>> $sets */
        $sets = [];
        $redis = $this->createStub(RedisService::class);
        $redis->method('get')->willReturnCallback(static function (string $key) use (&$values): ?string {
            return $values[$key] ?? null;
        });
        $redis->method('set')->willReturnCallback(function (string $key, string $value) use (&$values): bool {
            $isNew = !isset($values[$key]);
            $values[$key] = $value;
            if ($isNew && str_starts_with($key, 'chatrun:chat:')) {
                $this->whenNoted?->__invoke();
            }

            return true;
        });
        $redis->method('delete')->willReturnCallback(static function (string $key) use (&$values, &$sorted): bool {
            unset($values[$key], $sorted[$key]);

            return true;
        });
        $redis->method('expire')->willReturn(true);
        $redis->method('zAdd')->willReturnCallback(static function (string $key, float $score, string $member) use (&$sorted): bool {
            $sorted[$key][$member] = $score;

            return true;
        });
        $redis->method('zRangeByScore')->willReturnCallback(static function (string $key, string $min) use (&$sorted): array {
            $after = (float) ltrim($min, '(');
            $members = array_filter($sorted[$key] ?? [], static fn (float $score): bool => $score > $after);
            asort($members);

            return array_map(\strval(...), array_keys($members));
        });
        $redis->method('sAdd')->willReturnCallback(static function (string $key, string $member) use (&$sets): bool {
            $sets[$key][$member] = true;

            return true;
        });
        $redis->method('sRem')->willReturnCallback(static function (string $key, string $member) use (&$sets): bool {
            unset($sets[$key][$member]);

            return true;
        });
        $redis->method('sMembers')->willReturnCallback(static function (string $key) use (&$sets): array {
            return array_map(\strval(...), array_keys($sets[$key] ?? []));
        });

        return $redis;
    }

    /**
     * The rows of the chat, oldest first.
     *
     * @return list<array{BDIRECT: string, BUSERID: int, BAUTHORID: int|null, BSTATUS: string, BTEXT: string}>
     */
    private function rows(Chat $chat): array
    {
        /** @var list<array{BDIRECT: string, BUSERID: int, BAUTHORID: int|null, BSTATUS: string, BTEXT: string}> $rows */
        $rows = $this->entityManager()->getConnection()->fetchAllAssociative(
            'SELECT BDIRECT, BUSERID, BAUTHORID, BSTATUS, BTEXT FROM BMESSAGES WHERE BCHATID = ? ORDER BY BID',
            [$chat->getId()],
        );

        return $rows;
    }

    /**
     * The jobs of these classes that were queued since the last request.
     *
     * @param class-string ...$classes
     *
     * @return list<object>
     */
    private function jobs(string ...$classes): array
    {
        $jobs = [];
        foreach (['async_ai_high', 'async_extract', 'async_index'] as $name) {
            $transport = static::getContainer()->get('messenger.transport.'.$name);
            \assert($transport instanceof InMemoryTransport);
            foreach ($transport->getSent() as $envelope) {
                $jobs[] = $envelope->getMessage();
            }
        }

        return array_values(array_filter($jobs, static fn (object $job): bool => \in_array($job::class, $classes, true)));
    }

    /**
     * The events of a stream, in order.
     *
     * @return list<array<string, mixed>>
     */
    private static function events(string $frames): array
    {
        preg_match_all('/^data: (\{.*\})$/m', $frames, $found);

        return array_map(static fn (string $json): array => (array) json_decode($json, true, 512, \JSON_THROW_ON_ERROR), $found[1]);
    }
}
