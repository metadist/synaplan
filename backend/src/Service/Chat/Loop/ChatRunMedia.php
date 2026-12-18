<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Media\MediaJob;
use App\Service\ModelConfigService;

/**
 * Pictures, films and speech in a run. Each starts in the background and
 * the run goes on; `wait_for_media` hands the files over once they are
 * done. Making a file in the person's own chat never asks (§0 #187); the
 * account's limits and budget decide, as in the classic chat. A kind is
 * offered only when the install has a model for it.
 */
final readonly class ChatRunMedia
{
    public const IMAGE = 'create_image';
    public const VIDEO = 'create_video';
    public const SPEECH = 'create_speech';
    public const WAIT = 'wait_for_media';
    public const NAMES = [self::IMAGE, self::VIDEO, self::SPEECH, self::WAIT];

    /** The id of a wait the run queues itself before it ends; its result is a note, not a tool result. */
    public const OWN_WAIT = 'run_media_wait_';

    private const KINDS = [self::IMAGE => MediaJob::TYPE_IMAGE, self::VIDEO => MediaJob::TYPE_VIDEO, self::SPEECH => MediaJob::TYPE_AUDIO];
    private const CAPABILITIES = [self::IMAGE => 'TEXT2PIC', self::VIDEO => 'TEXT2VID', self::SPEECH => 'TEXT2SOUND'];

    private const AFTER = 'It starts in the background and returns at once, so start several at the same time and keep working meanwhile. '
        .'When you need the file itself, call wait_for_media; before your final answer the run waits for every one by itself.';

    public function __construct(
        private ChatRunMediaStart $start,
        private ChatRunMediaWait $wait,
        private ModelConfigService $models,
    ) {
    }

    /** The kind of media a start tool makes, or null for any other tool. */
    public static function kind(string $name): ?string
    {
        return self::KINDS[$name] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        $userId = (int) $scope->user->getId();
        $out = [];
        foreach (self::CAPABILITIES as $name => $capability) {
            if (null !== $this->models->getDefaultModel($capability, $userId)) {
                $out[] = self::declaration($name);
            }
        }

        return [] === $out ? [] : [...$out, self::declaration(self::WAIT)];
    }

    /** @param array{id: string, name: string, args: array<string, mixed>} $call */
    public static function ownWait(array $call): bool
    {
        return self::WAIT === $call['name'] && str_starts_with($call['id'], self::OWN_WAIT);
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, string $name, array $args): ChatToolResult
    {
        if (self::WAIT === $name) {
            return $this->wait->run($scope, $state, $args);
        }

        return $this->start->start($scope, $state, self::KINDS[$name], $args);
    }

    /** @return array<string, mixed> */
    private static function declaration(string $name): array
    {
        [$description, $properties, $required] = match ($name) {
            self::IMAGE => [
                'Make a picture in this chat from a description, or a new picture from pictures of the chat (to change, combine or restyle them). '.self::AFTER,
                [
                    'prompt' => ['type' => 'string', 'description' => 'What the picture shows, in detail: subject, style, light, mood. For a change of a picture, say what to change.'],
                    'file_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only to start from pictures of this chat: their file_ids.'],
                    'aspect_ratio' => ['type' => 'string', 'enum' => ChatRunMediaStart::IMAGE_ASPECTS, 'description' => 'Only when the person asked for a format: 3:4 or 2:3 is upright (portrait), 4:3 or 3:2 is wide (landscape), 16:9 is wide for screens, 9:16 is upright for phones, 1:1 is square.'],
                ],
                ['prompt'],
            ],
            self::VIDEO => [
                'Make a short film in this chat from a description, optionally starting from a picture of the chat. A film takes minutes. '.self::AFTER,
                [
                    'prompt' => ['type' => 'string', 'description' => 'What happens in the film: scene, action, camera, mood.'],
                    'file_id' => ['type' => 'integer', 'description' => 'Only to start from a picture of this chat: its file_id.'],
                    'seconds' => ['type' => 'integer', 'description' => 'Length in seconds, only when the person asked for one.'],
                    'aspect_ratio' => ['type' => 'string', 'enum' => ['16:9', '9:16', '1:1'], 'description' => 'Only when the person asked for a format; 9:16 is upright for phones.'],
                ],
                ['prompt'],
            ],
            self::SPEECH => [
                'Turn a text into spoken audio in this chat. It is never played by itself; the person plays it. '.self::AFTER,
                [
                    'text' => ['type' => 'string', 'description' => 'The exact words to speak, up to '.ChatRunMediaStart::MAX_SPEECH_CHARS.' characters. For a longer text call this tool once per part, in order.'],
                    'language' => ['type' => 'string', 'description' => 'Two-letter language code of the text, e.g. "de".'],
                ],
                ['text'],
            ],
            default => [
                'Wait until pictures, films or speech this run started are done, and get their file_ids for other tools. The run pauses without cost while it waits. Without media_ids it waits for all of them. A long list comes in parts: call it again for the rest.',
                ['media_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names from the media tools, such as "m1".']],
                [],
            ],
        };

        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => ['type' => 'object', 'properties' => $properties, 'required' => $required],
            ],
        ];
    }
}
