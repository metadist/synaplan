<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Service\File\CloudFileVersion;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use PHPUnit\Framework\TestCase;

final class CloudFileVersionTest extends TestCase
{
    private File $file;

    /** @var list<string> */
    private array $done = [];

    protected function setUp(): void
    {
        $this->file = (new File())->setSource('nextcloud')->setSourceId('77')->setSourceEtag('"v1"')->setKeepSynced(true);
    }

    public function testANewerVersionReplacesTheOneBefore(): void
    {
        self::assertTrue($this->replace(static fn () => null));
        self::assertSame(['begin', 'lock', 'write', 'flush', 'commit'], $this->done);
    }

    /** The upload had found the file before somebody saved it in the office editor. */
    public function testACopyChangedHereSinceTheUploadFoundItIsLeftAlone(): void
    {
        self::assertFalse($this->replace(fn () => CloudFileVersion::detach($this->file)));
        self::assertSame(['begin', 'lock', 'flush', 'commit'], $this->done, 'The upload is stored as a file of its own, so its bytes stay.');
    }

    public function testAVersionThatCouldNotBeWrittenIsTakenAway(): void
    {
        try {
            $this->replace(static fn () => throw new \RuntimeException('gone'));
            self::fail('The caller has to know.');
        } catch (\RuntimeException) {
            self::assertSame(['begin', 'rollback', 'undo'], $this->done);
        }
    }

    public function testOnlyFilesANewerVersionCanComeForAreDetached(): void
    {
        foreach (['nextcloud', 'opencloud', 'owncloud', 'outlook', 'notion', 'api'] as $source) {
            $this->file->setSource($source)->setSourceId('77');
            CloudFileVersion::detach($this->file);
            self::assertSame(['web_upload', null], [$this->file->getSource(), $this->file->getSourceId()], $source);
        }
        foreach (['mail_attachment', 'project_link', 'telegram', 'generated', 'chat_attachment'] as $source) {
            $this->file->setSource($source)->setSourceId('77');
            CloudFileVersion::detach($this->file);
            self::assertSame([$source, '77'], [$this->file->getSource(), $this->file->getSourceId()]);
        }
    }

    public function testAFileFollowsTheCloudUnlessSomebodyChangedItHere(): void
    {
        $this->file->setKeepSynced(false);
        self::assertTrue(CloudFileVersion::follow($this->database(static fn () => null), $this->file, '77'));
        self::assertTrue(CloudFileVersion::isFollowing($this->file));

        self::assertFalse(CloudFileVersion::follow($this->database(fn () => CloudFileVersion::detach($this->file)), $this->file, '77'));
        self::assertFalse(CloudFileVersion::isFollowing($this->file));
        self::assertFalse(CloudFileVersion::follow($this->database(static fn () => throw new EntityNotFoundException()), $this->file, '77'));
    }

    /** @param \Closure(): mixed $meanwhile what somebody else did before the row was locked */
    private function replace(\Closure $meanwhile): bool
    {
        return CloudFileVersion::replace($this->database($meanwhile), $this->file, function (): void {
            $this->done[] = 'write';
        }, function (): bool {
            $this->done[] = 'undo';

            return true;
        });
    }

    /** @param \Closure(): mixed $meanwhile */
    private function database(\Closure $meanwhile): EntityManagerInterface
    {
        $em = $this->createStub(EntityManagerInterface::class);
        foreach (['beginTransaction' => 'begin', 'flush' => 'flush', 'commit' => 'commit', 'rollback' => 'rollback'] as $method => $name) {
            $em->method($method)->willReturnCallback(function () use ($name): void {
                $this->done[] = $name;
            });
        }
        $em->method('refresh')->willReturnCallback(function (object $file, mixed $lock) use ($meanwhile): void {
            self::assertSame(LockMode::PESSIMISTIC_WRITE, $lock);
            $meanwhile();
            $this->done[] = 'lock';
        });

        return $em;
    }
}
