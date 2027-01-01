<?php

declare(strict_types=1);

namespace App\Service\Api;

/**
 * Readable text of the messages of a chat completion.
 *
 * Content is a plain string for text-only turns and a list of content parts
 * as soon as the turn carries an image or audio. Metering, the session
 * summary and the activity trail all want the text a human would read, not
 * the base64 payload of the attachment.
 */
final class OpenAiMessageText
{
    /**
     * What the person said, one entry for each of their messages.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<string>
     */
    public static function ofUser(array $messages): array
    {
        $said = array_filter($messages, static fn (array $message): bool => 'user' === ($message['role'] ?? ''));

        return array_values(array_map(static fn (array $message): string => self::of($message['content'] ?? ''), $said));
    }

    public static function of(mixed $content): string
    {
        if (\is_string($content)) {
            return $content;
        }
        if (!\is_array($content)) {
            return '';
        }

        $parts = array_map(static fn (mixed $part): string => match (true) {
            \is_string($part) => $part,
            \is_array($part) => self::ofPart($part),
            default => '',
        }, $content);

        return implode("\n", array_filter($parts, static fn (string $part): bool => '' !== $part));
    }

    /** @param array<array-key, mixed> $part */
    private static function ofPart(array $part): string
    {
        return match ($part['type'] ?? '') {
            'text' => \is_string($part['text'] ?? null) ? $part['text'] : '',
            'image_url' => '[image]',
            'input_audio' => '[audio]',
            'file' => '[file]',
            default => '',
        };
    }
}
