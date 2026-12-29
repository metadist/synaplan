<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatFileRepository;
use App\Service\Chat\Loop\ChatRunMedia;
use App\Service\Chat\Loop\ChatRunMediaRoom;
use App\Service\Chat\Loop\ChatRunMediaStart;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunReplyFiles;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\File\ConversationFileCatalog;
use App\Service\Media\MediaJob;
use App\Service\Message\Handler\Media\MediaGenerationRun;
use App\Service\Message\Handler\Media\MediaJobDetach;
use App\Service\Message\Handler\Media\MediaModel;
use App\Service\Message\Handler\Media\MediaModelChoice;
use App\Service\Message\Handler\Media\MediaModelResolver;
use App\Service\Message\Handler\Media\MediaPrompt;
use App\Service\Message\Handler\Media\MediaRefusal;
use App\Service\Message\Handler\Media\MediaRequestGuard;
use App\Service\Message\Handler\Media\MediaTurnBudget;
use App\Service\Message\Handler\Media\MediaTurnRequest;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;

/**
 * A media tool starts one job on the classic media path, with the account's
 * own limits, and returns at once: the run goes on while it renders.
 */
final class ChatRunMediaStartTest extends TestCase
{
    private const USER_ID = 7;
    private const CHAT_ID = 11;

    private bool $room = true;
    private ?MediaRefusal $refusal = null;
    private bool $asyncVideo = true;
    private int $effectiveUser = self::USER_ID;

    /** @var array<string, mixed> what the media run answers */
    private array $answer = ['metadata' => ['media_job' => ['job_id' => 'job-1', 'type' => 'image', 'state' => 'running']]];

    /** @var list<MediaTurnRequest> */
    private array $started = [];

    /** @var list<array<string, mixed>> */
    private array $classified = [];

    /** @var array<int, string> picture paths by file id in the chat */
    private array $pictures = [];

    public function testAStartedPictureIsListedAndTheRunGoesOn(): void
    {
        $state = $this->state();

        $result = $this->start()->start($this->scope(), $state, MediaJob::TYPE_IMAGE, ['prompt' => '  a red fox  ']);

        self::assertFalse($result->failed);
        self::assertStringContainsString('as m1 ("a red fox")', $result->text);
        self::assertStringContainsString('wait_for_media', $result->text);
        self::assertSame([['job' => 'job-1', 'kind' => 'image', 'label' => 'a red fox']], $state->media);
        self::assertSame(['run' => 'run-1', 'message' => 6, 'incognito' => false], $this->started[0]->options[MediaJob::OPT_CHAT_RUN]);
        self::assertSame('tools:pic', $this->classified[0]['topic']);
        self::assertSame('a red fox', $this->started[0]->prompt);
    }

    public function testAFilmTakesItsLengthFormatAndStartPicture(): void
    {
        $this->pictures[3] = '/uploads/7/still.png';
        $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_VIDEO, ['prompt' => 'a boat', 'file_id' => 3, 'seconds' => 6, 'aspect_ratio' => '9:16']);

        self::assertSame(6, $this->classified[0]['duration']);
        self::assertSame('9:16', $this->started[0]->options['aspect_ratio']);
        self::assertSame(['/uploads/7/still.png'], $this->started[0]->references->attachedImagePaths);
    }

    public function testThePictureToolOffersExactlyTheFormatsAStartTakes(): void
    {
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getDefaultModel')->willReturn(7);
        $media = new ChatRunMedia($this->start(), $this->createStub(ChatRunMediaWait::class), $models);

        $tools = array_column(array_column($media->declarations($this->scope()), 'function'), 'parameters', 'name');

        self::assertSame(ChatRunMediaStart::IMAGE_ASPECTS, $tools[ChatRunMedia::IMAGE]['properties']['aspect_ratio']['enum']);
        self::assertSame(['prompt'], $tools[ChatRunMedia::IMAGE]['required'], 'a format is only sent when the person asked for one');
        self::assertSame(['16:9', '9:16', '1:1'], $tools[ChatRunMedia::VIDEO]['properties']['aspect_ratio']['enum']);
    }

    public function testAPictureTakesTheFormatThePersonAskedFor(): void
    {
        $start = $this->start();
        foreach (['3:4', '16:9', '21:9', 'tall', ['3:4'], null] as $format) {
            $start->start($this->scope(), $this->state(), MediaJob::TYPE_IMAGE, ['prompt' => 'a fox', 'aspect_ratio' => $format]);
        }

        // A format the tool does not offer is no format: the model's own stays.
        self::assertSame(
            ['3:4', '16:9', null, null, null, null],
            array_map(static fn ($started): ?string => $started->options['aspect_ratio'] ?? null, $this->started),
        );
    }

    public function testAFilmDoesNotTakeAPictureFormat(): void
    {
        $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_VIDEO, ['prompt' => 'a boat', 'aspect_ratio' => '3:4']);

        self::assertArrayNotHasKey('aspect_ratio', $this->started[0]->options);
    }

    public function testAPictureStartsFromEveryPictureItNames(): void
    {
        $this->pictures = [3 => '/uploads/7/a.png', 4 => '/uploads/7/b.png', 5 => '/uploads/7/c.png', 6 => '/uploads/7/d.png'];

        $result = $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_IMAGE, ['prompt' => 'all four at one table', 'file_ids' => [3, 4, 5, 6, 3]]);

        self::assertFalse($result->failed);
        self::assertSame(['/uploads/7/a.png', '/uploads/7/b.png', '/uploads/7/c.png', '/uploads/7/d.png'], $this->started[0]->references->attachedImagePaths);
    }

    public function testARunStartsAsManyAsItIsAskedFor(): void
    {
        $start = $this->start();
        $state = $this->state();

        for ($i = 1; $i <= 250; ++$i) {
            $this->answer = ['metadata' => ['media_job' => ['job_id' => 'job-'.$i, 'type' => 'video', 'state' => 'running']]];
            self::assertFalse($start->start($this->scope(), $state, MediaJob::TYPE_VIDEO, ['prompt' => 'a boat'])->failed);
        }

        self::assertCount(250, $state->media);
        self::assertCount(250, $this->started);
    }

    public function testSpeechLongerThanOneFileSpeaksIsSplitByTheModelNotCutOff(): void
    {
        $result = $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_AUDIO, ['text' => str_repeat('word ', 1_000)]);

        self::assertTrue($result->failed);
        self::assertSame(\sprintf(ChatRunMediaStart::SPEECH_TOO_LONG, ChatRunMediaStart::MAX_SPEECH_CHARS), $result->text);
        self::assertSame([], $this->started);
    }

    public function testSpeechTakesItsLanguage(): void
    {
        $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_AUDIO, ['text' => 'Hallo zusammen', 'language' => 'DE']);

        self::assertSame(['topic' => 'tools:tts', 'language' => 'de'], $this->classified[0]);
    }

    public function testBadCallsStartNothing(): void
    {
        $start = $this->start();
        $state = $this->state();

        self::assertSame(ChatRunMediaStart::NO_PROMPT, $start->start($this->scope(), $state, MediaJob::TYPE_IMAGE, ['prompt' => ' '])->text);
        self::assertSame(ChatRunMediaStart::NO_TEXT, $start->start($this->scope(), $state, MediaJob::TYPE_AUDIO, [])->text);
        self::assertSame(ChatRunMediaStart::TOO_LONG, $start->start($this->scope(), $state, MediaJob::TYPE_IMAGE, ['prompt' => str_repeat('a', ChatRunMediaStart::MAX_CHARS + 1)])->text);
        self::assertSame(\sprintf(ChatRunMediaStart::NOT_A_PICTURE, 9), $start->start($this->scope(), $state, MediaJob::TYPE_IMAGE, ['prompt' => 'x', 'file_ids' => [9]])->text);
        self::assertSame(\sprintf(ChatRunMediaStart::NOT_A_PICTURE, 0), $start->start($this->scope(), $state, MediaJob::TYPE_IMAGE, ['prompt' => 'x', 'file_ids' => ['../etc']])->text);
        self::assertSame([], $this->started);
        self::assertSame([], $state->media);
    }

    public function testTheAccountsLimitOrBudgetIsSaidAndNothingStarts(): void
    {
        $this->refusal = new MediaRefusal('Your monthly image limit is reached.', []);

        $result = $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_IMAGE, ['prompt' => 'a fox']);

        self::assertTrue($result->failed);
        self::assertSame('Your monthly image limit is reached. Nothing was started.', $result->text);
        self::assertSame([], $this->started);
    }

    public function testInAChatOfSeveralPeopleTheLimitOfOneIsNotDescribed(): void
    {
        $this->refusal = new MediaRefusal('Your usage budget is used up.', []);

        $result = $this->start()->start($this->scope(shared: true), $this->state(), MediaJob::TYPE_IMAGE, ['prompt' => 'a fox']);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunMediaStart::SHARED_LIMIT.' Nothing was started.', $result->text);
        self::assertSame([], $this->started);
    }

    public function testAFullAccountWaitsForRoomInsteadOfGivingUp(): void
    {
        $this->room = false;

        self::assertTrue($this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_VIDEO, ['prompt' => 'a boat'])->waitsOnMedia());
        self::assertSame([], $this->started);
    }

    public function testAFilmModelThatCannotRenderInTheBackgroundIsNeverWaitedOnInline(): void
    {
        $this->asyncVideo = false;

        $result = $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_VIDEO, ['prompt' => 'a boat']);

        self::assertSame(ChatRunMediaStart::NO_BACKGROUND_FILM, $result->text);
        self::assertSame([], $this->started);
    }

    public function testAJobThatDidNotStartIsAFailureWithItsReason(): void
    {
        $this->answer = ['text' => 'You have too many renders running.', 'metadata' => ['error' => 'x']];

        $result = $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_IMAGE, ['prompt' => 'a fox']);

        self::assertTrue($result->failed);
        self::assertSame('You have too many renders running. Nothing was started.', $result->text);
    }

    public function testAStartThatLostTheLastRoomToAnotherTurnWaitsForIt(): void
    {
        $this->answer = ['text' => 'You have too many renders running.', 'metadata' => ['error' => 'x', MediaJobDetach::AT_CEILING => true]];
        $state = $this->state();

        self::assertTrue($this->start()->start($this->scope(), $state, MediaJob::TYPE_IMAGE, ['prompt' => 'a fox'])->waitsOnMedia());
        self::assertSame([], $state->media);
    }

    public function testATurnOfAnotherAccountStartsNothing(): void
    {
        $this->effectiveUser = 99;

        self::assertSame(ChatRunMediaStart::NOT_HERE, $this->start()->start($this->scope(), $this->state(), MediaJob::TYPE_IMAGE, ['prompt' => 'a fox'])->text);
        self::assertSame([], $this->started);
    }

    private function start(): ChatRunMediaStart
    {
        $message = $this->createStub(Message::class);
        $message->method('getLanguage')->willReturn('en');
        $reply = $this->createStub(ChatRunReplyFiles::class);
        $reply->method('incoming')->willReturn($message);
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(function (int $userId, int $chatId, ?string $group, int $id): ?File {
            if (!isset($this->pictures[$id])) {
                return null;
            }
            $file = $this->createStub(File::class);
            $file->method('getId')->willReturn($id);
            $file->method('getFileMime')->willReturn('image/png');

            return $file;
        });
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('absolutePath')->willReturnCallback(fn (File $file): ?string => $this->pictures[(int) $file->getId()] ?? null);
        $models = $this->createStub(MediaModelResolver::class);
        $models->method('choose')->willReturnCallback(function (Message $m, array $classification, MediaPrompt $prompt): MediaModelChoice {
            $this->classified[] = $classification;

            return new MediaModelChoice(41, (string) $prompt->mediaType, 'openai', 'model', false, $prompt->references);
        });
        $models->method('resolve')->willReturn(new MediaModel(41, 'openai', 'model', []));
        $models->method('effectiveUserId')->willReturnCallback(fn (): int => $this->effectiveUser);
        $guard = $this->createStub(MediaRequestGuard::class);
        $guard->method('refusal')->willReturn(null);
        $budget = $this->createStub(MediaTurnBudget::class);
        $budget->method('refusal')->willReturnCallback(fn (): ?MediaRefusal => $this->refusal);
        $media = $this->createStub(MediaGenerationRun::class);
        $media->method('execute')->willReturnCallback(function (MediaTurnRequest $request): array {
            $this->started[] = $request;

            return $this->answer;
        });
        $room = $this->createStub(ChatRunMediaRoom::class);
        $room->method('free')->willReturnCallback(fn (): bool => $this->room);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('supportsAsyncVideo')->willReturnCallback(fn (): bool => $this->asyncVideo);

        return new ChatRunMediaStart($reply, $files, $catalog, $models, $guard, $budget, $media, $room, $ai);
    }

    private function state(): ChatRunState
    {
        $state = new ChatRunState('run-1', self::USER_ID, self::CHAT_ID, 5, 'test', 'test', 'en', '', [], 0);
        $state->replyMessageId = 6;

        return $state;
    }

    private function scope(bool $shared = false): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT_ID);

        return new ChatRunScope($user, $chat, null, shared: $shared);
    }
}
