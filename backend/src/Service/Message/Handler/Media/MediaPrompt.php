<?php

namespace App\Service\Message\Handler\Media;

/**
 * The prompt a media turn renders, the media type the extraction asked for
 * (null when it could not tell) and the pictures the prompt was written for.
 *
 * `declined` is set when the extraction would not write a prompt: the
 * model's own sentence for the user, or '' when the provider stopped it.
 * The text is then empty and the turn ends without a provider call.
 */
final readonly class MediaPrompt
{
    public function __construct(
        public string $text,
        public ?string $mediaType,
        public MediaReferences $references,
        public ?string $declined = null,
    ) {
    }
}
