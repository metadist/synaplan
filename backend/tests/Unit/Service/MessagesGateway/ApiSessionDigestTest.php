<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\MessagesGateway;

use App\Message\SummarizeApiSessionCommand;
use App\Service\MessagesGateway\ApiSessionDigest;
use App\Service\MessagesGateway\ApiSessionStates;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** @phpstan-import-type State from ApiSessionStates */
final class ApiSessionDigestTest extends TestCase
{
    private const int GLM = 77;
    private const int OTHER = 78;

    public function testAModelGoesOnWithItsOwnSummary(): void
    {
        $digest = ApiSessionDigest::of($this->state(['summary' => 'The parser is fixed.', 'reader' => self::GLM], ['Add a test' => self::GLM]), self::GLM);

        self::assertSame(['', 'The parser is fixed.', ["Request: Add a test\nResponse: Done."]], [$digest->start, $digest->summary, $digest->entries]);
        self::assertSame('The parser is fixed and tested.', $digest->withSummary('The parser is fixed and tested.')->text());
    }

    public function testAnotherModelStartsAfreshBehindTheStartOfTheSession(): void
    {
        $digest = ApiSessionDigest::of($this->state(['summary' => 'The parser is fixed.', 'reader' => self::GLM], ['Private question' => self::GLM, 'Write the docs' => self::OTHER]), self::OTHER);

        self::assertSame('', $digest->summary);
        self::assertSame(["Request: Write the docs\nResponse: Done."], $digest->entries);
        self::assertSame('The parser is fixed. The docs are written.', $digest->withSummary('The docs are written.')->text());
    }

    /** The start is written down once and never handed to a model, not even to the one it came from. */
    public function testTheStartStaysWhenTheModelChangesBack(): void
    {
        $digest = ApiSessionDigest::of($this->state(['start' => 'The parser is fixed.', 'summary' => 'The docs are written.', 'reader' => self::OTHER], ['Release it' => self::GLM]), self::GLM);

        self::assertSame(['The parser is fixed. The docs are written.', ''], [$digest->start, $digest->summary]);
    }

    /** The first model gave no summary, so nothing but the person's own words tells how the session began. */
    public function testWithoutASummaryTheWordsOfThePersonAreTheStart(): void
    {
        $digest = ApiSessionDigest::of($this->state([], ['Fix the parser' => self::GLM, 'Write the docs' => self::OTHER]), self::OTHER);

        self::assertSame('Fix the parser The docs are written.', $digest->withSummary('The docs are written.')->text());
    }

    /** A long instruction in between must not hide what was asked last. */
    public function testTheLastRequestIsAlwaysInTheWordsOfThePerson(): void
    {
        $asked = ['Fix the parser', str_repeat('Explain every step. ', 60), 'Rename the class', 'Update the changelog'];
        $digest = ApiSessionDigest::of($this->state([], array_fill_keys($asked, SummarizeApiSessionCommand::NO_MODEL)), SummarizeApiSessionCommand::NO_MODEL);

        self::assertSame('Fix the parser Rename the class Update the changelog', $digest->inTheirWords()->text());
    }

    public function testALongLastRequestIsCutToTheRoomThereIs(): void
    {
        $asked = [str_repeat('Fix the parser. ', 60), 'In between', str_repeat('Update the changelog. ', 60)];
        $text = ApiSessionDigest::of($this->state([], array_fill_keys($asked, null)), null)->inTheirWords()->text();

        self::assertStringStartsWith('Fix the parser.', $text);
        self::assertStringContainsString('… Update the changelog.', $text);
        self::assertSame(600, mb_strlen($text));
    }

    public function testAnswersToToolsAloneLeaveTheWordsAsTheyAre(): void
    {
        $state = $this->state(['start' => 'Fix the parser', 'summary' => 'Add a test', 'reader' => null], ['' => null]);

        self::assertSame('Fix the parser Add a test', ApiSessionDigest::of($state, null)->inTheirWords()->text());
    }

    /** The release before kept the texts alone, and the model of the account read them. */
    public function testASessionOfTheReleaseBeforeGoesOn(): void
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem('s')->set(['summary' => 'The parser is fixed.', 'pending' => ['Request: Add a test', 5, ['text' => null]], 'countSinceRefresh' => 2, 'lastRefreshAt' => 9, 'chatId' => 3]));
        $state = (new ApiSessionStates($cache, new LockFactory(new InMemoryStore())))->read('s');

        self::assertSame([['text' => 'Request: Add a test', 'reader' => null]], $state['pending']);
        self::assertSame('The parser is fixed.', ApiSessionDigest::of($state, null)->summary);
        self::assertSame(['', []], [ApiSessionDigest::of($state, self::GLM)->summary, ApiSessionDigest::of($state, self::GLM)->entries]);
    }

    /**
     * @param array{start?: string, summary?: string, reader?: int|null} $sumUp
     * @param array<string, int|null>                                    $asked the requests and who may read each
     *
     * @return State
     */
    private function state(array $sumUp, array $asked): array
    {
        $pending = [];
        foreach ($asked as $request => $reader) {
            $pending[] = ['text' => 'Request: '.$request."\nResponse: Done.", 'reader' => $reader];
        }

        return ['pending' => $pending] + $sumUp + ApiSessionStates::EMPTY;
    }
}
