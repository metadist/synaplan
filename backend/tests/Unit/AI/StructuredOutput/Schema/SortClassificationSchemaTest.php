<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\StructuredOutput\Schema;

use App\AI\StructuredOutput\Schema\SortClassificationSchema;
use App\Prompt\PromptCatalog;
use PHPUnit\Framework\TestCase;

final class SortClassificationSchemaTest extends TestCase
{
    public function testBuildConstrainsBtopicToTheGivenTopicList(): void
    {
        $schema = SortClassificationSchema::build(['general', 'mediamaker', 'docsummary'], ['en', 'de']);

        $this->assertSame('sort_classification', $schema->name);
        $this->assertSame(['general', 'mediamaker', 'docsummary'], $schema->schema['properties']['BTOPIC']['enum']);
        $this->assertSame('string', $schema->schema['properties']['BTOPIC']['type']);
    }

    public function testBuildConstrainsBlangToTheGivenLanguageList(): void
    {
        $schema = SortClassificationSchema::build(['general'], ['de', 'en', 'it', 'es', 'fr', 'nl', 'pt', 'ru', 'sv', 'tr']);

        $this->assertSame(['de', 'en', 'it', 'es', 'fr', 'nl', 'pt', 'ru', 'sv', 'tr'], $schema->schema['properties']['BLANG']['enum']);
    }

    /**
     * Optional fields must be nullable TYPES (`["string", "null"]`), never
     * omittable keys — strict mode (OpenAI/Groq) requires every property in
     * `required` plus `additionalProperties: false`, which is incompatible
     * with "leave the key out when not applicable".
     */
    public function testOptionalFieldsAreNullableTypesNotOmittableKeys(): void
    {
        $schema = SortClassificationSchema::build(['general'], ['en']);
        $properties = $schema->schema['properties'];

        $this->assertSame('integer', $properties['BREADPAGES']['type']);
        $this->assertSame([0, 2, 3], $properties['BREADPAGES']['enum']);
        $this->assertSame(['boolean', 'null'], $properties['BMULTI']['type']);
        $this->assertSame(['string', 'null'], $properties['BEFFORT']['type']);
        $this->assertSame(['answer', 'lookup', 'research', null], $properties['BEFFORT']['enum']);
        $this->assertSame(['string', 'null'], $properties['BEFFORT_WHY']['type']);
        $this->assertContains(null, $properties['BEFFORT_WHY']['enum']);
        $this->assertSame(['string', 'null'], $properties['BMEDIA']['type']);
        $this->assertSame(['string', 'null'], $properties['BINPUTMODE']['type']);
        $this->assertSame(['integer', 'null'], $properties['BDURATION']['type']);
        $this->assertSame(['string', 'null'], $properties['BRESOLUTION']['type']);

        $this->assertContains(null, $properties['BMEDIA']['enum']);
        $this->assertContains(null, $properties['BINPUTMODE']['enum']);
        $this->assertContains(null, $properties['BRESOLUTION']['enum']);
    }

    public function testEveryPropertyIsListedInRequiredDespiteBeingNullable(): void
    {
        $schema = SortClassificationSchema::build(['general'], ['en']);

        $this->assertSame(
            ['BTOPIC', 'BLANG', 'BWEBSEARCH', 'BREADPAGES', 'BMULTI', 'BEFFORT', 'BEFFORT_WHY', 'BMEDIA', 'BINPUTMODE', 'BDURATION', 'BRESOLUTION'],
            $schema->schema['required'],
        );
        $this->assertSame(array_keys($schema->schema['properties']), $schema->schema['required']);
    }

    public function testAdditionalPropertiesAreForbidden(): void
    {
        $schema = SortClassificationSchema::build(['general'], ['en']);

        $this->assertFalse($schema->schema['additionalProperties']);
    }

    public function testBmediaEnumCoversTheThreeMediaTypes(): void
    {
        $schema = SortClassificationSchema::build(['mediamaker'], ['en']);

        $this->assertSame(['image', 'video', 'audio', null], $schema->schema['properties']['BMEDIA']['enum']);
    }

    public function testBresolutionEnumCoversTheThreeCanonicalResolutions(): void
    {
        $schema = SortClassificationSchema::build(['mediamaker'], ['en']);

        $this->assertSame(['720p', '1080p', '4K', null], $schema->schema['properties']['BRESOLUTION']['enum']);
    }

    public function testBinputmodeEnumCoversBothModes(): void
    {
        $schema = SortClassificationSchema::build(['mediamaker'], ['en']);

        $this->assertSame(['text_only', 'reference_images', null], $schema->schema['properties']['BINPUTMODE']['enum']);
    }

    /**
     * Defensive fallback: an empty topic/language list (a call site that
     * never loaded the catalog) must not produce a schema with an empty
     * `enum` array, which would reject every possible value.
     */
    public function testEmptyTopicListOmitsTheEnumConstraintInstead(): void
    {
        $schema = SortClassificationSchema::build([], []);

        $this->assertArrayNotHasKey('enum', $schema->schema['properties']['BTOPIC']);
        $this->assertArrayNotHasKey('enum', $schema->schema['properties']['BLANG']);
        $this->assertSame('string', $schema->schema['properties']['BTOPIC']['type']);
    }

    /**
     * Every value the sorter prompt's "Answer format" offers must be one the
     * schema accepts. A provider that enforces the schema token by token
     * leaves the model nothing to write for a value the prompt asks for but
     * the schema forbids: GLM on Hetzner filled BWEBSEARCH with whitespace up
     * to the token cap when the prompt said `0 | 1` and the schema said
     * boolean, and the sorter fell back to "general" after ~20 s.
     */
    public function testEveryValueThePromptOffersIsOneTheSchemaAccepts(): void
    {
        $properties = SortClassificationSchema::build(['general'], ['en'])->schema['properties'];
        $offered = self::answerFormatValues();

        foreach (['BWEBSEARCH', 'BREADPAGES', 'BMULTI', 'BEFFORT', 'BEFFORT_WHY', 'BMEDIA', 'BINPUTMODE', 'BRESOLUTION'] as $field) {
            $this->assertArrayHasKey($field, $offered, "The sorter prompt's answer format no longer lists {$field}");
        }

        foreach ($offered as $field => $values) {
            $this->assertArrayHasKey($field, $properties, "The sorter prompt offers {$field}, the schema has no such field");
            foreach ($values as $value) {
                $this->assertTrue(
                    self::accepts($properties[$field], $value),
                    sprintf('The sorter prompt offers %s for %s, the schema does not accept it', json_encode($value), $field),
                );
            }
        }
    }

    /**
     * The literal values each `* "FIELD": a | b` line of the sorter prompt
     * offers. Placeholder lists (`[KEYLIST]`) and bare type names
     * (`integer`) offer no literal and are skipped.
     *
     * @return array<string, list<mixed>>
     */
    private static function answerFormatValues(): array
    {
        $prompt = null;
        foreach (PromptCatalog::all() as $definition) {
            if ('tools:sort' === $definition['topic']) {
                $prompt = $definition['prompt'];
            }
        }
        self::assertIsString($prompt, 'PromptCatalog has no tools:sort prompt');

        preg_match_all('/^\* "(B[A-Z_]+)": (.+)$/m', $prompt, $matches, \PREG_SET_ORDER);
        $offered = [];
        foreach ($matches as [, $field, $spec]) {
            $spec = trim((string) preg_replace('/\s*\(.*\)$/', '', $spec));
            if (str_starts_with($spec, '[') || 'integer' === $spec) {
                continue;
            }
            $offered[$field] = array_map(
                static fn (string $literal): mixed => json_decode($literal, false, 512, \JSON_THROW_ON_ERROR),
                explode(' | ', $spec),
            );
        }

        return $offered;
    }

    /**
     * @param array<string, mixed> $property
     */
    private static function accepts(array $property, mixed $value): bool
    {
        if (isset($property['enum']) && !in_array($value, $property['enum'], true)) {
            return false;
        }

        foreach ((array) $property['type'] as $type) {
            $matches = match ($type) {
                'boolean' => is_bool($value),
                'integer' => is_int($value),
                'string' => is_string($value),
                'null' => null === $value,
                default => false,
            };
            if ($matches) {
                return true;
            }
        }

        return false;
    }
}
