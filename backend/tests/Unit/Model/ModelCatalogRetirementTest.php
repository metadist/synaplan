<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ModelCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the retirement registry that {@see ModelCatalog}::RETIREMENTS holds.
 *
 * The failure this exists to prevent is a quiet one (#1515): a release drops a
 * model from the catalog because the provider switched it off, and every
 * existing install keeps the row active, selectable and billable — because
 * ModelSeeder only ever writes rows the catalog still contains. Three of the
 * five hand-written retirement migrations were cleanups for exactly that.
 *
 * So the BID list is snapshotted. Removing a model from the catalog without
 * recording its retirement now fails here, at the moment the removal is
 * written, instead of on someone's install weeks later.
 *
 * Adding models is expected and cheap: re-record with
 *   UPDATE_MODEL_BID_SNAPSHOT=1 ./vendor/bin/phpunit tests/Unit/Model/ModelCatalogRetirementTest.php
 * and review the diff — it should contain only additions.
 */
final class ModelCatalogRetirementTest extends TestCase
{
    private const SNAPSHOT_FILE = __DIR__.'/__snapshots__/model_bids.json';

    /**
     * Entries the catalog dropped before rows carried keys. Their rows are
     * keyless, so the record has no key to keep. Only shrinks.
     */
    private const DROPPED_BEFORE_KEYS = [
        9, 17, 29, 30, 41, 49, 53, 69, 70, 73, 82, 83, 92, 93, 106, 109, 112, 121, 125, 126, 128, 129, 150, 151,
        160, 161, 163, 164, 165, 166, 180, 181, 193, 194, 204, 205, 206, 207, 232, 233, 234, 236, 251, 252, 253, 254, 255, 256,
    ];

    /**
     * The point of the whole registry: a BID that leaves the catalog must leave
     * behind a record of why, or installs keep serving it.
     */
    public function testEveryBidThatLeftTheCatalogHasARetirementRecord(): void
    {
        $current = self::catalogBids();
        $orphans = [];

        foreach (self::snapshotBids() as $bid) {
            if (in_array($bid, $current, true)) {
                continue;
            }
            if (ModelCatalog::isRetired($bid)) {
                continue;
            }
            $orphans[] = $bid;
        }

        self::assertSame([], $orphans, sprintf(
            "Model BID(s) %s were removed from ModelCatalog without a RETIREMENTS entry.\n"
            ."Existing installs still have those rows ACTIVE and SELECTABLE — dropping a model from the\n"
            ."catalog does not switch it off anywhere. Add an entry to ModelCatalog::RETIREMENTS (date,\n"
            .'successor key or an explicit null, reason); ModelRetirementSeeder applies it on deploy.',
            implode(', ', $orphans),
        ));
    }

    /**
     * Keeps the snapshot honest. Without this the guard above would rot: a BID
     * missing from the snapshot can never be detected as gone.
     */
    public function testTheBidSnapshotCoversEveryKnownModel(): void
    {
        $known = self::knownBids();

        if ('1' === getenv('UPDATE_MODEL_BID_SNAPSHOT')) {
            $this->record($known);
        }

        $missing = array_values(array_diff($known, self::snapshotBids()));

        self::assertSame([], $missing, sprintf(
            'New model BID(s) %s are not in the snapshot. Re-record with '
            .'UPDATE_MODEL_BID_SNAPSHOT=1 and commit %s.',
            implode(', ', $missing),
            self::SNAPSHOT_FILE,
        ));
    }

    /**
     * #2413: OpenAI shuts gpt-image-1 down on 2026-10-23 and gpt-image-1.5 on
     * 2026-12-01; both retire to GPT Image 2.5 Flare ahead of the shutdown.
     */
    public function testTheGptImage1RowsRetireToGptImage25Flare(): void
    {
        $flare = ModelCatalog::findBidByKey('openai:gpt-image-2.5-flare:text2pic');
        self::assertSame(348, $flare);

        foreach ([29 => 'gpt-image-1', 151 => 'gpt-image-1.5'] as $bid => $providerId) {
            $record = ModelCatalog::retirement($bid);
            self::assertNotNull($record, $providerId.' must be retired');
            self::assertSame($providerId, $record['providerId']);
            self::assertSame('openai:gpt-image-2.5-flare:text2pic', $record['successor']);
            self::assertSame($flare, ModelCatalog::successorBid($bid));
        }

        $successorRows = array_values(array_filter(
            ModelCatalog::all(),
            static fn (array $row): bool => 348 === $row['id'],
        ));
        self::assertNotEmpty($successorRows, 'GPT Image 2.5 Flare (BID 348) is missing from the catalog');
        $successorRow = $successorRows[0];
        self::assertSame(1, $successorRow['active']);
        self::assertSame(1, $successorRow['selectable']);
        self::assertFalse(ModelCatalog::isRetired(348));
    }

    /**
     * Google shut the three Veo 3.1 preview ids down on 2026-10-22. Gemini Omni
     * Flash is the Gemini API replacement already in the catalog.
     */
    public function testTheVeo31PreviewRowsRetireToGeminiOmniFlash(): void
    {
        $omni = ModelCatalog::findBidByKey('google:gemini-omni-1.2-flash:text2vid');
        self::assertSame(359, $omni);

        foreach ([
            45 => 'veo-3.1-generate-preview',
            195 => 'veo-3.1-fast-generate-preview',
            196 => 'veo-3.1-lite-generate-preview',
        ] as $bid => $providerId) {
            $record = ModelCatalog::retirement($bid);
            self::assertNotNull($record, $providerId.' must be retired');
            self::assertSame($providerId, $record['providerId']);
            self::assertSame('2026-10-22', $record['retiredOn']);
            self::assertSame('google:gemini-omni-1.2-flash:text2vid', $record['successor']);
            self::assertSame($omni, ModelCatalog::successorBid($bid));
        }

        self::assertFalse(ModelCatalog::isRetired(359));
        self::assertSame(
            359,
            ModelCatalog::findBidByKey(\App\Seed\DefaultModelConfigSeeder::recommendedDefaultKeys()['TEXT2VID']),
        );
    }

    /**
     * Google names gemini-3.5-flash-lite as the replacement for 3.1 Flash-Lite
     * and for new 2.5 Flash-Lite projects, and routes 2.5 Flash to it. It must
     * stay live so the cheap Google tier does not jump to 3.6 Flash.
     */
    public function testTheGoogleFlashLiteRowsRetireToGemini35FlashLite(): void
    {
        self::assertFalse(ModelCatalog::isRetired(356));
        self::assertFalse(ModelCatalog::isRetired(357));

        foreach ([
            170 => 'google:gemini-3.5-flash-lite:chat',
            171 => 'google:gemini-3.5-flash-lite:pic2text',
            191 => 'google:gemini-3.5-flash-lite:chat',
            192 => 'google:gemini-3.5-flash-lite:pic2text',
            226 => 'google:gemini-3.5-flash-lite:chat',
            227 => 'google:gemini-3.5-flash-lite:pic2text',
        ] as $bid => $successor) {
            self::assertSame($successor, ModelCatalog::retirement($bid)['successor'] ?? null, 'BID '.$bid);
            self::assertSame(ModelCatalog::findBidByKey($successor), ModelCatalog::successorBid($bid));
        }
    }

    /**
     * Google routes every gemini-4-argon request to gemini-4-carbon from
     * 2026-12-15 and bills it as Carbon. Stored Argon bindings follow Carbon
     * for chat and vision, the Argon rows are off, and Carbon stays live.
     */
    public function testTheGemini4ArgonRowsRetireToGemini4Carbon(): void
    {
        foreach ([
            400 => 'google:gemini-4-carbon:chat',
            401 => 'google:gemini-4-carbon:pic2text',
        ] as $bid => $successor) {
            $record = ModelCatalog::retirement($bid);
            self::assertNotNull($record, 'BID '.$bid);
            self::assertSame('gemini-4-argon', $record['providerId']);
            self::assertSame($successor, $record['successor']);

            $successorBid = ModelCatalog::successorBid($bid);
            self::assertNotNull($successorBid);
            self::assertFalse(ModelCatalog::isRetired($successorBid));
        }

        self::assertTrue(ModelCatalog::isFullyRetired('gemini-4-argon'));
        self::assertFalse(ModelCatalog::isFullyRetired('gemini-4-carbon'));
    }

    /**
     * DeepInfra stopped serving Kimi K2.5 and K2.7 Code through the
     * HuggingFace router, so both pins answer HTTP 400. Each row names Kimi
     * K2.6 as its successor, chat to chat and vision to vision, and K2.6
     * stays live. BID 128 retired to K2.7 Code once and must not end on a
     * retired row.
     */
    public function testTheKimiK25AndK27CodeRowsRetireToKimiK26(): void
    {
        $chat = 'huggingface:moonshotai/kimi-k2.6-deepinfra:chat';
        $vision = 'huggingface:moonshotai/kimi-k2.6-deepinfra:pic2text';

        foreach ([
            200 => ['moonshotai/Kimi-K2.5:deepinfra', $chat, 202],
            201 => ['moonshotai/Kimi-K2.5:deepinfra', $vision, 203],
            242 => ['moonshotai/Kimi-K2.7-Code:deepinfra', $chat, 202],
            243 => ['moonshotai/Kimi-K2.7-Code:deepinfra', $vision, 203],
        ] as $bid => [$providerId, $successor, $successorBid]) {
            $record = ModelCatalog::retirement($bid);
            self::assertNotNull($record, 'BID '.$bid);
            self::assertSame($providerId, $record['providerId']);
            self::assertSame($successor, $record['successor']);
            self::assertSame($successorBid, ModelCatalog::successorBid($bid), 'BID '.$bid);
        }

        self::assertSame(202, ModelCatalog::successorBid(128), 'BID 128 must follow the live Kimi row.');
        self::assertFalse(ModelCatalog::isRetired(202));
        self::assertFalse(ModelCatalog::isRetired(203));
        self::assertTrue(ModelCatalog::isFullyRetired('moonshotai/Kimi-K2.5:deepinfra'));
        self::assertTrue(ModelCatalog::isFullyRetired('moonshotai/Kimi-K2.7-Code:deepinfra'));
        self::assertFalse(ModelCatalog::isFullyRetired('moonshotai/Kimi-K2.6:deepinfra'));
    }

    /**
     * Groq, Mistral and OpenAI list these models as deprecated and name a
     * replacement (#4030). Each row follows to the replacement of its own
     * capability, and the replacement is a live row. BID 17 retired to the
     * Qwen 3.6 vision row once and must not end on a retired row.
     */
    public function testTheDeprecatedGroqMistralAndOpenAiRowsRetireToTheNamedReplacements(): void
    {
        foreach ([
            324 => ['qwen/qwen3.6-27b', 'groq:qwen/qwen3.8-27b:chat', 483],
            325 => ['qwen/qwen3.6-27b', 'groq:qwen/qwen3.8-27b:pic2text', 484],
            244 => ['mistral-medium-latest', 'mistral:mistral-large-4:chat', 387],
            248 => ['mistral-medium-latest', 'mistral:mistral-large-4:pic2text', 388],
            245 => ['mistral-large-2512', 'mistral:mistral-large-4:chat', 387],
            246 => ['voxtral-mini-latest', 'mistral:voxtral-mini-transcribe-3-0:sound2text', 485],
            247 => ['voxtral-mini-tts-2603', 'mistral:voxtral-mini-tts-3-0:text2sound', 486],
            389 => ['gpt-live-1', 'openai:gpt-live-1.1:voice2voice', 459],
        ] as $bid => [$providerId, $successor, $successorBid]) {
            $record = ModelCatalog::retirement($bid);
            self::assertNotNull($record, 'BID '.$bid);
            self::assertSame($providerId, $record['providerId']);
            self::assertSame($successor, $record['successor']);
            self::assertSame($successorBid, ModelCatalog::successorBid($bid), 'BID '.$bid);
            self::assertFalse(ModelCatalog::isRetired($successorBid), 'The successor of BID '.$bid.' is retired.');

            $retired = ModelCatalog::entry($bid);
            $replacement = ModelCatalog::entry($successorBid);
            self::assertNotNull($retired, 'BID '.$bid);
            self::assertNotNull($replacement, 'BID '.$successorBid);
            self::assertSame($retired['tag'], $replacement['tag'], 'BID '.$bid.' must keep its capability.');
            self::assertSame(1, $replacement['active'], 'BID '.$successorBid);
            self::assertSame(1, $replacement['selectable'], 'BID '.$successorBid);
        }

        self::assertSame(484, ModelCatalog::successorBid(17), 'BID 17 must follow the live Groq vision row.');
        self::assertTrue(ModelCatalog::isFullyRetired('qwen/qwen3.6-27b'));
        self::assertTrue(ModelCatalog::isFullyRetired('mistral-medium-latest'));
        self::assertFalse(ModelCatalog::isFullyRetired('qwen/qwen3.8-27b'));
        self::assertFalse(ModelCatalog::isFullyRetired('mistral-large-4'));
    }

    /**
     * The successor rows carry the price the provider publishes: Groq $0.80 /
     * $4.00 per 1M tokens, Voxtral Mini Transcribe 3 $0.0035 per minute and
     * Voxtral Mini TTS 3 $13 per 1M characters.
     */
    public function testTheNewSuccessorRowsCarryThePublishedPrice(): void
    {
        foreach ([483, 484] as $bid) {
            $row = ModelCatalog::entry($bid);
            self::assertNotNull($row, 'BID '.$bid);
            self::assertSame('qwen/qwen3.8-27b', $row['providerId']);
            self::assertSame([0.80, 'per1M', 4.00, 'per1M'], [$row['priceIn'], $row['inUnit'], $row['priceOut'], $row['outUnit']]);
        }

        $transcribe = ModelCatalog::entry(485);
        self::assertNotNull($transcribe);
        self::assertSame('voxtral-mini-transcribe-3-0', $transcribe['providerId']);
        self::assertSame([0.0035, 'permin'], [$transcribe['priceIn'], $transcribe['inUnit']]);
        self::assertSame('per_second', $transcribe['json']['pricing_mode'] ?? null);

        $speech = ModelCatalog::entry(486);
        self::assertNotNull($speech);
        self::assertSame('voxtral-mini-tts-3-0', $speech['providerId']);
        self::assertSame([0.000013, 'perChar'], [$speech['priceIn'], $speech['inUnit']]);
        self::assertSame('per_character', $speech['json']['pricing_mode'] ?? null);
        self::assertSame(0.000013, $speech['json']['mode_prices']['input_cost_per_character'] ?? null);
    }

    /**
     * Perplexity ended support for Sonar Chat Completions and the catalog has
     * no other Perplexity chat row, so both rows retire without a successor
     * (#4030). A stored binding then falls to the capability default.
     */
    public function testTheSonarRowsRetireWithoutASuccessor(): void
    {
        foreach ([342 => 'sonar', 343 => 'sonar-pro'] as $bid => $providerId) {
            $record = ModelCatalog::retirement($bid);
            self::assertNotNull($record, $providerId.' must be retired');
            self::assertSame($providerId, $record['providerId']);
            self::assertSame('2026-09-27', $record['retiredOn']);
            self::assertNull($record['successor']);
            self::assertNull(ModelCatalog::successorBid($bid));
            self::assertStringContainsString('https://docs.perplexity.ai/', $record['reason']);
        }

        $live = array_filter(
            ModelCatalog::findByService('Perplexity'),
            static fn (array $row): bool => 1 === (int) $row['active'],
        );
        self::assertSame([], $live, 'A live Perplexity row would be the successor to record.');
    }

    /**
     * A retirement whose row is still active is worse than no retirement: the
     * registry claims the model is dead while the seeder keeps shipping it as
     * usable. The catalog derives the flags from the registry, so this asserts
     * the derivation rather than an author's memory.
     */
    public function testARetiredModelStillInTheCatalogIsSwitchedOff(): void
    {
        $live = [];

        foreach (ModelCatalog::all() as $model) {
            $bid = (int) $model['id'];
            if (!ModelCatalog::isRetired($bid)) {
                continue;
            }
            if (0 !== (int) ($model['active'] ?? 0) || 0 !== (int) ($model['selectable'] ?? 0)) {
                $live[] = $bid;
            }
        }

        self::assertSame([], $live, sprintf(
            'BID(s) %s are recorded as retired but ModelCatalog::all() still reports them as '
            .'active/selectable. The derivation in ModelCatalog::rows() is broken.',
            implode(', ', $live),
        ));
    }

    /**
     * The point of deriving instead of asking: a row that claims to be active
     * must come out switched off anyway. Before this, "set active/selectable to
     * 0 as well" was a second manual step, and the only thing standing between
     * forgetting it and a fresh install offering a dead model was this test.
     */
    public function testTheRegistryOverridesARowThatStillClaimsToBeActive(): void
    {
        $retiredBid = array_key_first(ModelCatalog::retirements());
        self::assertNotNull($retiredBid, 'The registry is empty, so there is nothing to derive from.');

        $rows = ModelCatalog::withRetirementsApplied([
            ['id' => $retiredBid, 'active' => 1, 'selectable' => 1],
            ['id' => -1, 'active' => 1, 'selectable' => 1],
        ]);

        self::assertSame(0, $rows[0]['active'], "Retired BID {$retiredBid} was left active.");
        self::assertSame(0, $rows[0]['selectable'], "Retired BID {$retiredBid} was left selectable.");
        self::assertSame(1, $rows[1]['active'], 'A model that is not retired must be left untouched.');
        self::assertSame(1, $rows[1]['selectable'], 'A model that is not retired must be left untouched.');
    }

    #[DataProvider('retirementProvider')]
    public function testRetirementDateIsAnIsoDate(int $bid, array $record): void
    {
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}$/',
            $record['retiredOn'],
            "BID {$bid}: retiredOn must be YYYY-MM-DD.",
        );
        self::assertSame(
            $record['retiredOn'],
            (new \DateTimeImmutable($record['retiredOn']))->format('Y-m-d'),
            "BID {$bid}: retiredOn is not a real calendar date.",
        );
    }

    #[DataProvider('retirementProvider')]
    public function testRetirementCarriesAReason(int $bid, array $record): void
    {
        self::assertNotSame('', trim($record['reason']), "BID {$bid}: a retirement needs a reason an operator can read.");
    }

    /**
     * An install may hold a catalog model under another id than the catalog
     * names. Once the entry leaves the catalog, the key its record keeps is
     * the only way to that row, so dropping an entry means copying its key
     * into the record: `'key' => ModelCatalog::key($row)`.
     */
    #[DataProvider('retirementProvider')]
    public function testARetirementTheCatalogDroppedKeepsItsKey(int $bid, array $record): void
    {
        $key = $record['key'] ?? null;
        if (null !== ModelCatalog::entry($bid)) {
            self::assertNull($key, "BID {$bid}: the catalog still holds the entry and gives its key.");

            return;
        }
        if (in_array($bid, self::DROPPED_BEFORE_KEYS, true)) {
            self::assertNull($key, "BID {$bid}: dropped before keys; drop it from DROPPED_BEFORE_KEYS when it gains one.");

            return;
        }

        self::assertIsString($key, "BID {$bid} left ModelCatalog::MODELS: copy its catalog key into the RETIREMENTS record as 'key'.");
        self::assertStringContainsString(
            ModelCatalog::shortKeyOf('', $record['providerId']).':',
            $key,
            "BID {$bid}: the kept key names another model than providerId.",
        );
    }

    /**
     * Without the provider id there is no guard, and the seeder would happily
     * mark a BID dead that an operator has since pointed at a live model.
     */
    #[DataProvider('retirementProvider')]
    public function testRetirementCarriesTheProviderIdItGuardsOn(int $bid, array $record): void
    {
        self::assertNotSame('', trim($record['providerId']), "BID {$bid}: providerId is the seeder's guard and cannot be empty.");
    }

    /**
     * A successor key that no longer resolves would silently degrade to "no
     * successor", which is a different and weaker statement than the registry
     * intends.
     */
    #[DataProvider('retirementProvider')]
    public function testRecordedSuccessorResolvesToExactlyOneModel(int $bid, array $record): void
    {
        if (null === $record['successor']) {
            self::assertNull(ModelCatalog::successorBid($bid));

            return;
        }

        self::assertNotNull(
            ModelCatalog::successorBid($bid),
            "BID {$bid}: successor key '{$record['successor']}' does not resolve to exactly one catalog entry. "
            .'Either fix the key or record null, which means "no replacement" on purpose.',
        );
    }

    /**
     * Repointing to a model that is itself retired just moves the problem.
     */
    #[DataProvider('retirementProvider')]
    public function testSuccessorIsNotItselfRetired(int $bid, array $record): void
    {
        $successorBid = ModelCatalog::successorBid($bid);

        if (null === $successorBid) {
            self::assertNull($record['successor'], "BID {$bid}: unresolved successor, see the resolution test.");

            return;
        }

        self::assertFalse(
            ModelCatalog::isRetired($successorBid),
            "BID {$bid}: successor {$successorBid} is itself retired. Point at a live model instead.",
        );
    }

    /**
     * The suggestion the availability report prints must be safe to paste: a
     * live row of the same provider and capability. A suggestion that needed
     * checking before it could be used would be worth nothing.
     */
    public function testSuggestedSuccessorIsALiveSiblingOfTheSameCapability(): void
    {
        $byBid = [];
        foreach (ModelCatalog::all() as $model) {
            $byBid[(int) $model['id']] = $model;
        }

        $checked = 0;

        foreach (array_keys(ModelCatalog::retirements()) as $bid) {
            $retiredRow = $byBid[$bid] ?? null;
            if (null === $retiredRow) {
                self::assertNull(
                    ModelCatalog::suggestSuccessorKey($bid),
                    "BID {$bid} is not in the catalog, so its capability is unknown and nothing may be suggested.",
                );
                continue;
            }

            $suggestion = ModelCatalog::suggestSuccessorKey($bid);
            if (null === $suggestion) {
                continue;
            }

            $suggestedBid = ModelCatalog::findBidByKey($suggestion);
            self::assertNotNull($suggestedBid, "BID {$bid}: suggested key '{$suggestion}' does not resolve.");
            self::assertNotSame($bid, $suggestedBid, "BID {$bid}: suggested itself.");
            self::assertFalse(ModelCatalog::isRetired($suggestedBid), "BID {$bid}: suggested retired BID {$suggestedBid}.");
            self::assertSame(1, (int) $byBid[$suggestedBid]['active'], "BID {$bid}: suggested inactive BID {$suggestedBid}.");
            self::assertSame($retiredRow['tag'], $byBid[$suggestedBid]['tag'], "BID {$bid}: suggested a different capability.");
            self::assertSame(
                ModelCatalog::normalizeProvider((string) $retiredRow['service']),
                ModelCatalog::normalizeProvider((string) $byBid[$suggestedBid]['service']),
                "BID {$bid}: suggested another provider, whose key the operator may not hold.",
            );
            ++$checked;
        }

        self::assertGreaterThan(0, $checked, 'No retired row is still in the catalog, so nothing was actually checked.');
    }

    /**
     * A long-context tier keyed on a model nobody can select any more is dead
     * config that reads like a live rate — and dropping it was another line on
     * the retirement checklist that only a person could remember.
     *
     * Past usage does not need the tier: the cost was stored on the usage row
     * when the request was billed. The tier is keyed by providerId and applies
     * to every tag of that model, so it stays legitimate as long as one row
     * still carries the id.
     */
    public function testNoLongContextTierIsKeyedOnAModelThatIsFullyRetired(): void
    {
        $liveProviderIds = [];
        foreach (ModelCatalog::all() as $model) {
            if (1 === (int) ($model['active'] ?? 0)) {
                $liveProviderIds[(string) $model['providerId']] = true;
            }
        }

        $stale = [];
        foreach (ModelCatalog::retirements() as $record) {
            $providerId = $record['providerId'];
            if (isset($liveProviderIds[$providerId])) {
                continue;
            }
            if (null !== ModelCatalog::contextPricing($providerId)) {
                $stale[$providerId] = true;
            }
        }

        self::assertSame([], array_keys($stale), sprintf(
            'ModelCatalog::CONTEXT_PRICING still prices a long-context tier for %s, which no live row '
            .'carries any more. Drop the tier together with the last row of that model.',
            implode(', ', array_keys($stale)),
        ));
    }

    public function testARetirementNeverPointsAtItself(): void
    {
        foreach (array_keys(ModelCatalog::retirements()) as $bid) {
            self::assertNotSame($bid, ModelCatalog::successorBid($bid), "BID {$bid} is its own successor.");
        }
    }

    /**
     * @return \Generator<string, array{int, array{providerId: string, retiredOn: string, successor: string|null, reason: string}}>
     */
    public static function retirementProvider(): \Generator
    {
        foreach (ModelCatalog::retirements() as $bid => $record) {
            yield "BID {$bid}" => [$bid, $record];
        }
    }

    /**
     * @return int[]
     */
    private static function catalogBids(): array
    {
        return array_map(static fn (array $model): int => (int) $model['id'], ModelCatalog::all());
    }

    /**
     * Everything the codebase knows about: shipped today, plus everything we
     * ever retired.
     *
     * @return int[]
     */
    private static function knownBids(): array
    {
        $bids = array_values(array_unique(array_merge(
            self::catalogBids(),
            array_keys(ModelCatalog::retirements()),
        )));
        sort($bids);

        return $bids;
    }

    /**
     * @return int[]
     */
    private static function snapshotBids(): array
    {
        self::assertFileExists(
            self::SNAPSHOT_FILE,
            'Missing model BID snapshot. Generate it once with UPDATE_MODEL_BID_SNAPSHOT=1 and commit '.self::SNAPSHOT_FILE,
        );

        $decoded = json_decode((string) file_get_contents(self::SNAPSHOT_FILE), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('bids', $decoded);
        self::assertIsArray($decoded['bids']);

        return array_map('intval', $decoded['bids']);
    }

    /**
     * @param int[] $bids
     */
    private function record(array $bids): void
    {
        $directory = \dirname(self::SNAPSHOT_FILE);
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        file_put_contents(self::SNAPSHOT_FILE, json_encode([
            '_comment' => 'Every BID ModelCatalog has ever shipped. Append-only: a BID that leaves the '
                .'catalog must gain a ModelCatalog::RETIREMENTS entry, never disappear from here. '
                .'Re-record with UPDATE_MODEL_BID_SNAPSHOT=1.',
            'bids' => $bids,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }
}
