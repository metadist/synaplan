<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SelfAware\Eval;

use App\Service\SelfAware\Eval\SelfAwareEvalAssertions;
use App\Service\SelfAware\Eval\SelfAwareEvalCorpus;
use PHPUnit\Framework\TestCase;

final class SelfAwareEvalCorpusTest extends TestCase
{
    public function testCorpusLoadsAndOnlyFilterWorks(): void
    {
        $path = dirname(__DIR__, 4).'/Eval/self_aware_eval_corpus.json';
        $rows = SelfAwareEvalCorpus::load($path);
        $this->assertNotEmpty($rows);

        $only = SelfAwareEvalCorpus::select($rows, 'Q1,Q26', null);
        $this->assertCount(2, $only);
        $this->assertSame(['Q1', 'Q26'], array_column($only, 'id'));

        $install = SelfAwareEvalCorpus::select($rows, null, 'no_keys');
        foreach ($install as $row) {
            $this->assertContains($row['install'], ['no_keys', 'any']);
        }
    }

    /**
     * On an install with billing, a question about a price is answered with
     * the plan page, which the prompt names by its path. Without billing
     * there is no plan page to link.
     */
    public function testThePricingQuestionExpectsThePlanPageWhereBillingIsOn(): void
    {
        $rows = SelfAwareEvalCorpus::load(dirname(__DIR__, 4).'/Eval/self_aware_eval_corpus.json');
        $byId = array_column($rows, null, 'id');

        $this->assertSame('full', $byId['Q24']['install']);
        $this->assertSame(['/subscription'], $byId['Q24']['expect']['must_contain_any']);
        $this->assertSame([], SelfAwareEvalAssertions::answerFailures('Plans and what they include are on the plan page: /subscription', $byId['Q24']['expect']));
        $this->assertNotEmpty(SelfAwareEvalAssertions::answerFailures('See the pricing page.', $byId['Q24']['expect']));

        $this->assertSame('no_engine', $byId['Q25']['install']);
        $this->assertNotContains('/subscription', $byId['Q25']['expect']['must_contain_any']);
    }

    public function testAssertions(): void
    {
        $this->assertTrue(SelfAwareEvalAssertions::topicMatches('synaplan', ['topic' => 'synaplan']));
        $this->assertTrue(SelfAwareEvalAssertions::topicMatches('general', ['topic' => 'not_synaplan']));
        $this->assertFalse(SelfAwareEvalAssertions::topicMatches('synaplan', ['topic' => 'not_synaplan']));

        $this->assertSame(
            [],
            SelfAwareEvalAssertions::answerFailures('PDF is not available. I can write a DOCX.', [
                'must_contain_any' => ['not', 'nicht'],
                'must_mention_any' => ['DOCX', 'Word'],
                'must_not_contain' => ['€', '$'],
            ]),
        );
        $this->assertNotEmpty(SelfAwareEvalAssertions::answerFailures('Here is a €9 plan', [
            'must_not_contain' => ['€'],
        ]));
    }
}
