<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\File;
use App\Repository\FileIndexingQuery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FileIndexingQueryTest extends KernelTestCase
{
    public function testAFileHoldsExactlyTheTextOfItsRow(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();
        try {
            $text = "Grüße, 東京 \u{1F6A4}\r\n\tzwei  \n";
            $file = (new File())->setUserId(0)->setFilePath('a.txt')->setFileName('a.txt')->setFileType('txt')->setFileText($text);
            $em->persist($file);
            $em->flush();
            $id = (int) $file->getId();
            $rows = self::getContainer()->get(FileIndexingQuery::class);

            self::assertTrue($rows->holds($id, $text));
            self::assertFalse($rows->holds($id, trim($text)));
            self::assertFalse($rows->holds($id + 1, $text));
            $file->setFileText('');
            $em->flush();
            self::assertFalse($rows->holds($id, ''));
        } finally {
            $em->rollback();
        }
    }
}
