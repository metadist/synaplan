<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\AI\Import\ModelImportApplier;
use App\DTO\AdminModelCreateRequest;
use App\Model\ModelCatalog;

/**
 * The tags a model row can carry, read from the code and not from a
 * database: the catalog a release ships, the tags an import writes, and
 * the tags an admin can give a row by hand.
 *
 * The seat rule gives a class to chat rows and vision rows. A test of the
 * rule walks every other tag with this list, so a tag that is added later
 * is tested without anyone remembering to add it.
 */
final class CatalogTags
{
    /** The tags the seat rule gives a class. */
    private const WITH_A_CLASS = ['chat', 'pic2text'];

    /**
     * The tags of the catalog in code that have no class.
     *
     * @return list<string>
     */
    public static function ofTheCatalogWithoutAClass(): array
    {
        $tags = array_map(static fn (array $row): string => strtolower((string) $row['tag']), ModelCatalog::all());

        return array_values(array_diff(array_unique($tags), self::WITH_A_CLASS));
    }

    /**
     * The tags only an import or an admin gives a row: no row of the
     * catalog carries them.
     *
     * @return list<string>
     */
    public static function givenByHandOnly(): array
    {
        $byHand = (new \ReflectionClassConstant(AdminModelCreateRequest::class, 'ALLOWED_TAGS'))->getValue();
        $tags = array_merge(ModelImportApplier::ALLOWED_TAGS, is_array($byHand) ? $byHand : []);

        return array_values(array_diff(array_unique($tags), self::WITH_A_CLASS, self::ofTheCatalogWithoutAClass()));
    }

    /**
     * What a row of this tag is asked for when it is used for what it is:
     * the first capability that names the tag, or the tag in upper case
     * when none does (`mem` is asked for as `MEM`).
     */
    public static function ownCapability(string $tag): string
    {
        $capability = array_search($tag, ModelCatalog::CAPABILITY_TAGS, true);

        return is_string($capability) ? $capability : strtoupper($tag);
    }

    /**
     * The capabilities a chat turn or a picture step asks a model for.
     *
     * @return list<string>
     */
    public static function chatAndVisionCapabilities(): array
    {
        return array_keys(array_filter(
            ModelCatalog::CAPABILITY_TAGS,
            static fn (string $tag): bool => in_array($tag, self::WITH_A_CLASS, true),
        ));
    }
}
