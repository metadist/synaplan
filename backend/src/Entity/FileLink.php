<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\FileLinkRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A public link to one file of its owner. The token is the only thing a
 * reader needs, so it is long and random; the link ends at its expiry or
 * when the owner revokes it.
 */
#[ORM\Entity(repositoryClass: FileLinkRepository::class)]
#[ORM\Table(name: 'BFILELINKS')]
#[ORM\UniqueConstraint(name: 'uniq_file_link_file', columns: ['BFILEID'])]
#[ORM\UniqueConstraint(name: 'uniq_file_link_token', columns: ['BTOKEN'])]
#[ORM\Index(columns: ['BUSERID'], name: 'idx_file_link_user')]
class FileLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BFILEID', type: 'bigint')]
    private int $fileId;

    #[ORM\Column(name: 'BUSERID', type: 'bigint')]
    private int $userId;

    #[ORM\Column(name: 'BTOKEN', length: 64)]
    private string $token;

    /** Unix seconds; null for a link without an end. */
    #[ORM\Column(name: 'BEXPIRES', type: 'bigint', nullable: true)]
    private ?int $expires;

    #[ORM\Column(name: 'BCREATED', type: 'bigint')]
    private int $created;

    public function __construct(int $fileId, int $userId, string $token, ?int $expires, int $created)
    {
        $this->fileId = $fileId;
        $this->userId = $userId;
        $this->token = $token;
        $this->expires = $expires;
        $this->created = $created;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFileId(): int
    {
        return $this->fileId;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getExpires(): ?int
    {
        return $this->expires;
    }

    public function getCreated(): int
    {
        return $this->created;
    }

    public function isExpired(int $now): bool
    {
        return null !== $this->expires && $this->expires <= $now;
    }
}
