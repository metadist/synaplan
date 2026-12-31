<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use App\Doctrine\RetiredColumnsSchemaListener;
use App\Entity\User;
use App\Entity\WidgetSession;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\StringType;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use PHPUnit\Framework\TestCase;

final class RetiredColumnsSchemaListenerTest extends TestCase
{
    public function testDeclaresTheRetiredPreviewOfAWidgetSession(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('BWIDGET_SESSIONS');

        (new RetiredColumnsSchemaListener())->postGenerateSchemaTable(
            new GenerateSchemaTableEventArgs($this->metadata(WidgetSession::class, 'BWIDGET_SESSIONS'), $schema, $table),
        );

        $column = $table->getColumn('BLAST_MESSAGE_PREVIEW');
        self::assertInstanceOf(StringType::class, $column->getType());
        self::assertSame(255, $column->getLength());
        self::assertFalse($column->getNotnull(), 'a new session does not name the column');
    }

    public function testLeavesOtherTablesAlone(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('BUSER');

        (new RetiredColumnsSchemaListener())->postGenerateSchemaTable(
            new GenerateSchemaTableEventArgs($this->metadata(User::class, 'BUSER'), $schema, $table),
        );

        self::assertSame([], $table->getColumns());
    }

    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function metadata(string $class, string $tableName): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->setPrimaryTable(['name' => $tableName]);

        return $metadata;
    }
}
