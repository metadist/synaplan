<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\File;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectFileRepository;
use App\Service\File\FileFailure;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\ProjectSource;
use PHPUnit\Framework\TestCase;

/**
 * A file that could not be read says why, as the code the page turns into a
 * sentence in the person's language.
 */
final class ProjectSourceFailureTest extends TestCase
{
    public function testAnEncryptedMailSaysWhyItCouldNotBeRead(): void
    {
        $mail = (new File())->setFileType('eml')->setFileName('sealed.eml')->setStatus('error')
            ->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::MAIL_ENCRYPTED);

        $source = $this->presenter()->present($mail);

        self::assertSame(ProjectSource::STATE_FAILED, $source->state);
        self::assertSame(FileFailure::MAIL_ENCRYPTED, $source->toArray()['failure']);
    }

    public function testAFileThatWasReadHasNoFailure(): void
    {
        $file = (new File())->setFileType('pdf')->setFileName('offer.pdf')->setVectorState(File::VECTOR_STATE_VECTORIZED);

        self::assertNull($this->presenter()->present($file)->toArray()['failure']);
    }

    private function presenter(): ProjectSourcePresenter
    {
        return new ProjectSourcePresenter($this->createStub(FolderFileQuery::class), $this->createStub(ProjectFileRepository::class));
    }
}
