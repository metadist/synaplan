<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * The pictures one document names by a web address, each looked up once.
 */
final class AddressedPictures
{
    /** @var array<string, string|null> */
    private array $found = [];

    /**
     * @param \Closure(string): ?string $load the picture's bytes, or null when this address may not or cannot be loaded
     */
    public function __construct(private readonly \Closure $load)
    {
    }

    /** For a document whose addresses nobody vouches for. */
    public static function none(): self
    {
        return new self(static fn (string $address): ?string => null);
    }

    public function bytes(string $address): ?string
    {
        if (!\array_key_exists($address, $this->found)) {
            $this->found[$address] = ($this->load)($address);
        }

        return $this->found[$address];
    }

    /**
     * The web addresses the document asked for and did not get.
     *
     * @return list<string>
     */
    public function leftOut(): array
    {
        return array_values(array_filter(
            array_map(strval(...), array_keys($this->found, null, true)),
            static fn (string $address): bool => 1 === preg_match('#^https?://#i', $address),
        ));
    }
}
