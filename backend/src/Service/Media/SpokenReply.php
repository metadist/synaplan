<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;

/**
 * An answer read aloud, stored as an audio file. It belongs to its message:
 * no entry in the file manager is made for it, and it goes with the chat
 * ({@see \App\Repository\DeletedMessageFiles::spokenReplies()}). Audio
 * somebody asked for is a file of its own and never comes here.
 */
final readonly class SpokenReply
{
    private const SERVED_AT = '/api/v1/files/uploads/';

    private function __construct(
        public string $relativePath,
        public ?string $provider,
        public ?string $model,
        public ?string $modelId,
    ) {
    }

    /**
     * @param array<string, mixed> $speech what `AiFacade::synthesize()` returned
     */
    public static function of(array $speech): self
    {
        $text = static fn (string $key): ?string => isset($speech[$key]) && '' !== (string) $speech[$key] ? (string) $speech[$key] : null;

        return new self((string) $speech['relativePath'], $text('provider'), $text('model'), $text('model_id'));
    }

    public function url(): string
    {
        return self::SERVED_AT.$this->relativePath;
    }

    /**
     * The player shows on the message, with the model that spoke.
     */
    public function attachTo(Message $reply): void
    {
        $reply->setFile(1);
        $reply->setFilePath($this->url());
        $reply->setFileType('audio');
        if (null !== $this->provider) {
            $reply->setMeta(MessageMeta::KEY_SPOKEN_BY, $this->provider);
        }
        if (null !== $this->model) {
            $reply->setMeta('ai_audio_model', $this->model);
        }
        if (null !== $this->modelId) {
            $reply->setMeta('ai_audio_model_id', $this->modelId);
        }
    }

    /**
     * For audio no stored message names: as a session-only file it stays out
     * of the file list, and `app:files:reap-ephemeral` deletes it.
     */
    public function keepForTheReaper(GeneratedFileRegistrar $files, int $userId): ?File
    {
        return $files->register($userId, $this->relativePath, 'audio', null, $this->provider, ephemeral: true);
    }
}
