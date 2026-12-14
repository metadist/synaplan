<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Repository\ChatFileRepository;
use App\Repository\FileRepository;
use App\Service\Chat\Loop\ChatRunMedia;
use App\Service\Chat\Loop\ChatRunMediaRoom;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Media\MediaJob;
use PHPUnit\Framework\TestCase;

/**
 * `wait_for_media` hands over a file only once it is in the run's chat,
 * names what failed, and waits while anything it waits for is still made.
 */
final class ChatRunMediaWaitTest extends TestCase
{
    private const USER_ID = 7;
    private const CHAT_ID = 11;

    /** @var array<string, MediaJob> */
    private array $jobs = [];

    /** @var array<string, int> file ids by path */
    private array $files = [];

    /** @var list<int> file ids that are in the run's chat */
    private array $inChat = [];

    /** @var list<string> jobs that were cancelled */
    private array $cancelled = [];

    private bool $room = true;

    public function testNothingStartedHasNothingToWaitFor(): void
    {
        $result = $this->wait()->run($this->scope(), $this->state(), []);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunMediaWait::NOTHING, $result->text);
    }

    public function testAnUnknownNameIsRefused(): void
    {
        $state = $this->state(['job' => 'a', 'kind' => 'image', 'label' => 'a fox']);

        self::assertSame(ChatRunMediaWait::UNKNOWN, $this->wait()->run($this->scope(), $state, ['media_ids' => ['m2']])->text);
    }

    public function testItWaitsWhileTheJobRuns(): void
    {
        $this->job('a', MediaJob::STATUS_RUNNING);
        $state = $this->state(['job' => 'a', 'kind' => 'image', 'label' => 'a fox']);

        self::assertTrue($this->wait()->run($this->scope(), $state, [])->waitsOnMedia());
        self::assertFalse($this->wait()->ready($this->scope(), $this->pending($state)));
    }

    public function testADoneFileIsHandedOverOnlyOnceItIsInTheChat(): void
    {
        $this->job('a', MediaJob::STATUS_COMPLETED, '7/2026/12/fox.png');
        $this->files['7/2026/12/fox.png'] = 90;
        $state = $this->state(['job' => 'a', 'kind' => 'image', 'label' => 'a fox']);

        self::assertTrue($this->wait()->run($this->scope(), $state, [])->waitsOnMedia(), 'The file is not in the chat yet.');

        $this->inChat[] = 90;
        $result = $this->wait()->run($this->scope(), $state, ['media_ids' => ['m1']]);

        self::assertFalse($result->failed);
        self::assertStringContainsString('m1 picture "a fox" · file_id 90', $result->text);
        self::assertSame([90], $state->made);
        self::assertTrue($state->media[0]['told'] ?? false);
    }

    public function testFailedStoppedAndLostJobsAreNamedAndNeverClaimed(): void
    {
        $this->job('a', MediaJob::STATUS_FAILED, null, 'The provider refused the prompt.');
        $this->job('b', MediaJob::STATUS_CANCELLED);
        $state = $this->state(
            ['job' => 'a', 'kind' => 'video', 'label' => 'a boat'],
            ['job' => 'b', 'kind' => 'audio', 'label' => 'hello'],
            ['job' => 'c', 'kind' => 'image', 'label' => 'gone'],
        );

        $text = $this->wait()->run($this->scope(), $state, [])->text;

        self::assertStringContainsString('do not claim them', $text);
        self::assertStringContainsString('m1 film "a boat": The provider refused the prompt.', $text);
        self::assertStringContainsString('m2 speech "hello": '.ChatRunMediaWait::STOPPED, $text);
        self::assertStringContainsString('m3 picture "gone": '.ChatRunMediaWait::GONE, $text);
        self::assertSame([], $state->made);
    }

    public function testAJobOfAnotherAccountIsLost(): void
    {
        $this->job('a', MediaJob::STATUS_COMPLETED, '8/2026/12/fox.png', null, 8);
        $state = $this->state(['job' => 'a', 'kind' => 'image', 'label' => 'a fox']);

        self::assertStringContainsString(ChatRunMediaWait::GONE, $this->wait()->run($this->scope(), $state, [])->text);
    }

    public function testAStartWaitsForRoomAndGoesOnOnceThereIsSome(): void
    {
        $state = $this->state();
        $state->pending = [['id' => 'c1', 'name' => ChatRunMedia::VIDEO, 'args' => ['prompt' => 'a boat']]];
        $this->room = false;
        self::assertFalse($this->wait()->ready($this->scope(), $state));

        $this->room = true;
        self::assertTrue($this->wait()->ready($this->scope(), $state));
    }

    public function testStopCancelsOnlyWhatIsStillMade(): void
    {
        $this->job('a', MediaJob::STATUS_RUNNING);
        $state = $this->state(['job' => 'a', 'kind' => 'video', 'label' => 'a boat'], ['job' => 'b', 'kind' => 'image', 'label' => 'done', 'file' => 4]);

        $this->wait()->cancelOpen($state);

        self::assertSame(['a'], $this->cancelled);
        self::assertSame(ChatRunMediaWait::STOPPED, $state->media[0]['error'] ?? null);
        self::assertSame(4, $state->media[1]['file'] ?? null);
    }

    private function wait(): ChatRunMediaWait
    {
        $room = $this->createStub(ChatRunMediaRoom::class);
        $room->method('free')->willReturnCallback(fn (): bool => $this->room);
        $room->method('job')->willReturnCallback(function (int $userId, string $key): ?MediaJob {
            $job = $this->jobs[$key] ?? null;

            return null !== $job && $job->getUserId() === $userId ? $job : null;
        });
        $room->method('cancel')->willReturnCallback(function (int $userId, string $key): void {
            $this->cancelled[] = $key;
        });
        $files = $this->createStub(FileRepository::class);
        $files->method('findOneBy')->willReturnCallback(fn (array $by): ?File => isset($this->files[$by['filePath']]) && self::USER_ID === $by['userId'] ? $this->file($this->files[$by['filePath']]) : null);
        $chatFiles = $this->createStub(ChatFileRepository::class);
        $chatFiles->method('findInChat')->willReturnCallback(fn (int $userId, int $chatId, ?string $group, int $id): ?File => \in_array($id, $this->inChat, true) ? $this->file($id) : null);

        return new ChatRunMediaWait($room, $files, $chatFiles);
    }

    private function job(string $key, string $status, ?string $path = null, ?string $error = null, int $userId = self::USER_ID): void
    {
        $job = (new MediaJob($key))->setUserId($userId)->setType(MediaJob::TYPE_IMAGE)->setStatus($status);
        if (null !== $path) {
            $job->setResult(['file' => ['url' => '/api/v1/files/uploads/'.$path, 'type' => 'image']]);
        }
        if (null !== $error) {
            $job->setError($error);
        }
        $this->jobs[$key] = $job;
    }

    private function file(int $id): File
    {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn($id);

        return $file;
    }

    /** @param array{job: string, kind: string, label: string, file?: int} ...$media */
    private function state(array ...$media): ChatRunState
    {
        $state = new ChatRunState('run-1', self::USER_ID, self::CHAT_ID, 5, 'test', 'test', 'en', '', [], 0);
        $state->media = array_values($media);

        return $state;
    }

    private function pending(ChatRunState $state): ChatRunState
    {
        $state->pending = [['id' => 'c1', 'name' => ChatRunMedia::WAIT, 'args' => []]];

        return $state;
    }

    private function scope(): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT_ID);

        return new ChatRunScope($user, $chat, null);
    }
}
