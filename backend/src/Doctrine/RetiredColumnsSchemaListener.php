<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Declares columns that the entities no longer map but the database still
 * holds, so `doctrine:schema:validate` stays in sync while they wait for
 * their DROP.
 *
 * A column the previous release still maps cannot be dropped in the release
 * that unmaps it: during a rolling deploy the old nodes still SELECT it. So
 * the unmapping release lists the column here, and a later release drops the
 * column and its entry together. See docs/MIGRATIONS.md, "Dropping a column".
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class RetiredColumnsSchemaListener
{
    /**
     * Table name => column name => [DBAL type, column options].
     *
     * @var array<string, array<string, array{string, array<string, mixed>}>>
     */
    private const RETIRED_COLUMNS = [
        // A copy of the last message; the chat is read instead.
        'BWIDGET_SESSIONS' => [
            'BLAST_MESSAGE_PREVIEW' => [Types::STRING, ['length' => 255, 'notnull' => false]],
        ],
    ];

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $args): void
    {
        $table = $args->getClassTable();
        $columns = self::RETIRED_COLUMNS[$args->getClassMetadata()->getTableName()] ?? [];

        foreach ($columns as $name => [$type, $options]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $options);
            }
        }
    }
}
