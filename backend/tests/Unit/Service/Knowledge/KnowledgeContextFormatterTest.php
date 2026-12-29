<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Knowledge;

use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\SelfAware\Docs\PlatformDocsHit;
use App\Service\SelfAware\Docs\PlatformDocsHits;
use PHPUnit\Framework\TestCase;

final class KnowledgeContextFormatterTest extends TestCase
{
    public function testFormatRagAndMemoriesAndClamp(): void
    {
        $fmt = new KnowledgeContextFormatter();

        $rag = $fmt->formatRagContext([
            ['id' => 2, 'chunk_text' => ' second '],
            ['id' => 1, 'chunk_text' => ' first '],
        ]);
        $this->assertStringContainsString('[Source 1] first', $rag);
        $this->assertStringContainsString('[Source 2] second', $rag);

        $shared = $fmt->formatRagContext([
            [
                'chunk_id' => 1,
                'chunk_text' => 'playbook',
                'file_name' => 'q3.pdf',
                'shared' => true,
                'owner_name' => 'Ada',
            ],
        ]);
        $this->assertStringContainsString('q3.pdf (Ada)', $shared);

        $mem = $fmt->formatMemoriesContext([
            ['id' => 9, 'key' => 'k', 'value' => 'v'],
        ]);
        $this->assertStringContainsString('[ID: 9] k: v', $mem);
        $this->assertStringContainsString('[Memory:ID]', $mem);

        $clamped = $fmt->combineAndClamp('ABCDEFGHIJ', '', 5);
        $this->assertSame("ABCDE\n…", $clamped);
    }

    public function testFormatPlatformDocsContextRendersDocPillsAndRules(): void
    {
        $fmt = new KnowledgeContextFormatter();
        $block = $fmt->formatPlatformDocsContext(new PlatformDocsHits([
            new PlatformDocsHit(
                'channels',
                'Channels: WhatsApp & Email',
                'https://docs.synaplan.com/channels',
                'Using',
                'Connect WhatsApp via the Meta Business API.',
                0.8,
            ),
            new PlatformDocsHit(
                'widget',
                'Widget Integration',
                'https://docs.synaplan.com/widget',
                'Using',
                'Embed the chat widget with a script tag.',
                0.7,
            ),
        ]));

        $this->assertStringContainsString('[Doc:channels] Channels: WhatsApp & Email', $block);
        $this->assertStringContainsString('[Doc:widget] Widget Integration', $block);
        $this->assertStringContainsString('ONE slug per bracket', $block);
        $this->assertStringContainsString('Never invent slugs', $block);
        $this->assertSame('', (new KnowledgeContextFormatter())->formatPlatformDocsContext(new PlatformDocsHits([])));
    }

    public function testFormatDigestContextEmptyInputYieldsEmptyString(): void
    {
        $this->assertSame('', (new KnowledgeContextFormatter())->formatDigestContext([]));
    }

    public function testFormatDigestContextRendersLinesExcerptAndReferenceRules(): void
    {
        $fmt = new KnowledgeContextFormatter();

        $block = $fmt->formatDigestContext([
            $this->digest(1234, 'office rent letter about the increase', excerpt: "Dear Sir,\nthe rent rises."),
            $this->digest(5678, 'insurance policy renewal', sourceDate: 0, channel: ''),
        ]);

        $this->assertStringContainsString('## Older conversations', $block);
        $this->assertStringContainsString('[Msg: 1234 | 2026-05-01 | web] office rent letter about the increase', $block);
        // Multi-line excerpt is blockquoted under its digest line.
        $this->assertStringContainsString("> Dear Sir,\n> the rent rises.", $block);
        // Missing source date / channel fall back to readable placeholders.
        $this->assertStringContainsString('[Msg: 5678 | unknown date | chat] insurance policy renewal', $block);
        $this->assertStringContainsString('[Message:ID]', $block);
        $this->assertStringContainsString('Never invent IDs', $block);
    }

    public function testFormatDigestContextDropsExcerptsBeforeDigestLines(): void
    {
        $fmt = new KnowledgeContextFormatter();

        $digests = [
            $this->digest(1, 'first title', excerpt: str_repeat('x', 500)),
            $this->digest(2, 'second title', excerpt: str_repeat('y', 500)),
        ];

        // Budget fits both lines + rules but only one excerpt.
        $block = $fmt->formatDigestContext($digests, 1200);

        $this->assertStringContainsString('first title', $block);
        $this->assertStringContainsString('second title', $block);
        $this->assertStringContainsString(str_repeat('x', 500), $block);
        $this->assertStringNotContainsString(str_repeat('y', 500), $block);
        $this->assertLessThanOrEqual(1200, mb_strlen($block));
    }

    public function testFormatDigestContextReturnsEmptyWhenNoLineFits(): void
    {
        $fmt = new KnowledgeContextFormatter();

        $block = $fmt->formatDigestContext([$this->digest(1, str_repeat('t', 400))], 300);

        $this->assertSame('', $block);
    }

    public function testFormatOtherChatTailRendersRecentMessagesAndReferenceRules(): void
    {
        $block = (new KnowledgeContextFormatter())->formatOtherChatTail([
            $this->digest(99, 'I prefer teal', 'Please remember I prefer teal.'),
        ]);

        $this->assertStringContainsString('Recent messages from another conversation', $block);
        $this->assertStringContainsString('[Msg: 99', $block);
        $this->assertStringContainsString('I prefer teal', $block);
        $this->assertStringContainsString('[Message:ID]', $block);
        $this->assertSame('', (new KnowledgeContextFormatter())->formatOtherChatTail([]));
    }

    /**
     * #3527: the memory list is the current state, and each line says when
     * the person last changed it.
     */
    public function testMemoriesCarryTheirDateAndTheRuleThatTheyAreCurrent(): void
    {
        $block = (new KnowledgeContextFormatter())->formatMemoriesContext([
            ['id' => 9, 'key' => 'favorite_color', 'value' => 'Lieblingsfarbe ist grün', 'updated' => 1_777_636_800],
            ['id' => 4, 'key' => 'city', 'value' => 'Berlin'],
        ]);

        $this->assertStringContainsString("[ID: 4] city: Berlin\n[ID: 9 | updated 2026-05-01] favorite_color: Lieblingsfarbe ist grün\n", $block);
        $this->assertStringContainsString(KnowledgeContextFormatter::MEMORIES_ARE_CURRENT_RULE, $block);
        $this->assertLessThan(
            strpos($block, 'Only use memories'),
            strpos($block, KnowledgeContextFormatter::MEMORIES_ARE_CURRENT_RULE),
            'the rule that settles a contradiction stands before the rule about relevance',
        );
    }

    /**
     * Inside a conversation the newer of a memory and a statement counts,
     * and the model cannot see when a message was written. So a memory that
     * changed since the conversation began says where the change falls:
     * after everything said so far, or before the user's last messages. A
     * memory older than the whole conversation carries no mark, and what the
     * user says here is newer than it.
     */
    public function testAMemoryChangedDuringTheConversationSaysWhereItsChangeFalls(): void
    {
        $earlier = [
            ['at' => 1_000, 'user' => true],
            ['at' => 1_010, 'user' => false],
            ['at' => 2_000, 'user' => true],
            ['at' => 2_010, 'user' => false],
            ['at' => 3_000, 'user' => true],
            ['at' => 3_010, 'user' => false],
        ];

        $block = (new KnowledgeContextFormatter())->formatMemoriesContext([
            ['id' => 1, 'key' => 'older', 'value' => 'than the conversation', 'updated' => 900],
            ['id' => 2, 'key' => 'after', 'value' => 'everything', 'updated' => 3_500],
            ['id' => 3, 'key' => 'before', 'value' => 'the last message', 'updated' => 2_500],
            ['id' => 4, 'key' => 'before', 'value' => 'the last two', 'updated' => 1_500],
            ['id' => 5, 'key' => 'between', 'value' => 'the last question and its answer', 'updated' => 3_005],
            ['id' => 6, 'key' => 'same', 'value' => 'second as the last question', 'updated' => 3_000],
            ['id' => 7, 'key' => 'no', 'value' => 'date'],
        ], $earlier);

        $this->assertStringContainsString("[ID: 1 | updated 1970-01-01] older: than the conversation\n", $block);
        $this->assertStringContainsString('[ID: 2 | updated 1970-01-01 | newer than everything said here so far] after: everything', $block);
        $this->assertStringContainsString("[ID: 3 | updated 1970-01-01 | newer than everything said here before the user's last message] before: the last message", $block);
        $this->assertStringContainsString("[ID: 4 | updated 1970-01-01 | newer than everything said here before the user's last 2 messages] before: the last two", $block);
        $this->assertStringContainsString('[ID: 5 | updated 1970-01-01 | newer than everything said here so far] between:', $block);
        $this->assertStringContainsString('[ID: 6 | updated 1970-01-01 | newer than everything said here so far] same:', $block);
        $this->assertStringContainsString("[ID: 7] no: date\n", $block);
    }

    public function testWithoutEarlierMessagesNoMemoryIsMarked(): void
    {
        $block = (new KnowledgeContextFormatter())->formatMemoriesContext([
            ['id' => 2, 'key' => 'city', 'value' => 'Berlin', 'updated' => 3_500],
        ]);

        $this->assertStringContainsString("[ID: 2 | updated 1970-01-01] city: Berlin\n", $block);
    }

    public function testAMemoryChangedSinceTheSummarizedPartBeganIsMarkedAndBeatsTheSummary(): void
    {
        // The conversation began at 1000; the turns up to 2999 are only in the summary.
        $replayed = [
            ['at' => 3_000, 'user' => true],
            ['at' => 3_010, 'user' => false],
        ];

        $block = (new KnowledgeContextFormatter())->formatMemoriesContext([
            ['id' => 1, 'key' => 'older', 'value' => 'than the conversation', 'updated' => 900],
            ['id' => 2, 'key' => 'during', 'value' => 'the summarized part', 'updated' => 1_500],
            ['id' => 3, 'key' => 'after', 'value' => 'everything', 'updated' => 3_500],
        ], $replayed, 1_000);

        $this->assertStringContainsString("[ID: 1 | updated 1970-01-01] older: than the conversation\n", $block);
        $this->assertStringContainsString("[ID: 2 | updated 1970-01-01 | newer than everything said here before the user's last message] during:", $block);
        $this->assertStringContainsString('[ID: 3 | updated 1970-01-01 | newer than everything said here so far] after:', $block);
        $this->assertStringContainsString(KnowledgeContextFormatter::MEMORIES_ARE_CURRENT_RULE."\n".KnowledgeContextFormatter::SUMMARY_IS_OLDER_RULE."\n", $block);
    }

    public function testTheSummaryRuleIsLeftOutWhenNoMemoryIsMarked(): void
    {
        $block = (new KnowledgeContextFormatter())->formatMemoriesContext([
            ['id' => 1, 'key' => 'older', 'value' => 'than the conversation', 'updated' => 900],
        ], [['at' => 3_000, 'user' => true]], 1_000);

        $this->assertStringNotContainsString(KnowledgeContextFormatter::SUMMARY_IS_OLDER_RULE, $block);
    }

    public function testWithoutASummaryItsRuleIsLeftOut(): void
    {
        $block = (new KnowledgeContextFormatter())->formatMemoriesContext([
            ['id' => 3, 'key' => 'after', 'value' => 'everything', 'updated' => 3_500],
        ], [['at' => 3_000, 'user' => true]]);

        $this->assertStringContainsString('newer than everything said here so far] after:', $block);
        $this->assertStringNotContainsString(KnowledgeContextFormatter::SUMMARY_IS_OLDER_RULE, $block);
    }

    public function testOlderMessagesSayThatTheMemoriesAreCurrent(): void
    {
        $fmt = new KnowledgeContextFormatter();

        $this->assertStringContainsString(
            KnowledgeContextFormatter::OLDER_MESSAGES_RULE,
            $fmt->formatDigestContext([$this->digest(1, 'favorite colour teal')]),
        );
        $this->assertStringContainsString(
            KnowledgeContextFormatter::OLDER_MESSAGES_RULE,
            $fmt->formatOtherChatTail([$this->digest(1, 'favorite colour teal')]),
        );
    }

    /**
     * #3527: an older answer is quoted without its citations, so the model
     * has no id of a memory that may be gone to copy.
     */
    public function testQuotedOlderMessagesReachThePromptWithoutTheirCitations(): void
    {
        $fmt = new KnowledgeContextFormatter();
        $items = [
            $this->digest(
                77,
                'Deine Lieblingsfarbe ist Teal. [Memory:1796649562357527]',
                "Deine Lieblingsfarbe ist Teal. [Memory:1796649562357527]\nSiehe [Message:55] dazu.",
            ),
            $this->digest(78, 'only a citation as the excerpt', '[Memory:123]'),
        ];

        foreach ([$fmt->formatOtherChatTail($items), $fmt->formatDigestContext($items)] as $block) {
            $this->assertStringContainsString("[Msg: 77 | 2026-05-01 | web] Deine Lieblingsfarbe ist Teal.\n", $block);
            $this->assertStringContainsString("> Deine Lieblingsfarbe ist Teal.\n> Siehe dazu.\n", $block);
            $this->assertStringContainsString("[Msg: 78 | 2026-05-01 | web] only a citation as the excerpt\n", $block);
            $this->assertStringNotContainsString('1796649562357527', $block);
            $this->assertStringNotContainsString('[Memory:', $block);
            $this->assertStringNotContainsString('[Message:55]', $block);
            $this->assertStringNotContainsString(">\n", $block, 'an excerpt that was only a citation leaves no empty quote');
            // The rule how to cite stays: it is the block's own text.
            $this->assertStringContainsString('cite as [Message:ID]', $block);
        }
    }

    /**
     * @return array{message_id: int, chat_id: int, title: string, channel: string, source_date: int, excerpt: string|null}
     */
    private function digest(
        int $messageId,
        string $title,
        ?string $excerpt = null,
        int $sourceDate = 1_777_636_800, // 2026-05-01 12:00 UTC — date() safe for any server TZ
        string $channel = 'web',
    ): array {
        return [
            'message_id' => $messageId,
            'chat_id' => 10,
            'title' => $title,
            'channel' => $channel,
            'source_date' => $sourceDate,
            'excerpt' => $excerpt,
        ];
    }
}
