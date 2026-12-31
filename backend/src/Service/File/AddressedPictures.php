<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * The pictures one document names by an address, each looked up once.
 */
final class AddressedPictures
{
    private const WEB = '#^https?://#i';
    /** A picture that stands in the text itself: nothing is loaded for it. */
    private const INLINE = '#^data:image/[a-z+]+;base64,([a-z0-9+/=]+)$#i';
    private const FORMATS = [ImageSignature::JPEG, ImageSignature::PNG, ImageSignature::GIF, ImageSignature::WEBP];
    /** A 24 megapixel photo passes. */
    private const MAX_PIXELS = 25_000_000;

    /** @var array<string, string|null> */
    private array $found = [];

    /**
     * @param \Closure(string): ?string $load the bytes behind a web address, or null when it may not or cannot be loaded
     */
    public function __construct(private readonly \Closure $load)
    {
    }

    /** For a document whose addresses nobody vouches for. */
    public static function none(): self
    {
        return new self(static fn (string $address): ?string => null);
    }

    /** The bytes of a picture a document can hold, or null. */
    public function bytes(string $address): ?string
    {
        if (!\array_key_exists($address, $this->found)) {
            $bytes = match (true) {
                self::isWeb($address) => ($this->load)($address),
                1 === preg_match(self::INLINE, $address, $match) => (string) base64_decode($match[1], true),
                default => null,
            };
            $this->found[$address] = null !== $bytes && self::isPicture($bytes) ? $bytes : null;
        }

        return $this->found[$address];
    }

    public static function isWeb(string $address): bool
    {
        return 1 === preg_match(self::WEB, $address);
    }

    /** The document shows this picture only as a link after all. */
    public function leaveOut(string $address): void
    {
        $this->found[$address] = null;
    }

    /**
     * The web addresses the document asked for and did not get.
     *
     * @return list<string>
     */
    public function leftOut(): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys($this->found, null, true)), self::isWeb(...)));
    }

    private static function isPicture(string $bytes): bool
    {
        if (!\in_array(ImageSignature::of($bytes), self::FORMATS, true)) {
            return false;
        }
        $size = @getimagesizefromstring($bytes);

        return false !== $size && $size[0] > 0 && $size[1] > 0 && $size[0] * $size[1] <= self::MAX_PIXELS;
    }
}
