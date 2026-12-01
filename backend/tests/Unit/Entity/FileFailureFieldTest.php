<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\File;
use PHPUnit\Framework\TestCase;

/**
 * BFAILURE says why a file could not be read. It lives exactly as long as the
 * failed state: the list's state sync keeps it, a later success drops it.
 */
final class FileFailureFieldTest extends TestCase
{
    public function testAFailedFileKeepsItsReasonThroughAStateSync(): void
    {
        $file = new File();
        $file->setVectorState(File::VECTOR_STATE_FAILED, 'mail_encrypted');

        $file->setVectorState(File::VECTOR_STATE_FAILED);

        self::assertSame('mail_encrypted', $file->getFailure());
    }

    public function testAnyOtherStateDropsTheReason(): void
    {
        $file = new File();
        $file->setVectorState(File::VECTOR_STATE_FAILED, 'no_text');
        $file->setVectorState(File::VECTOR_STATE_PENDING);
        self::assertNull($file->getFailure());

        $file->setVectorState(File::VECTOR_STATE_FAILED, 'no_text');
        $file->markVectorized();
        self::assertNull($file->getFailure());
    }
}
