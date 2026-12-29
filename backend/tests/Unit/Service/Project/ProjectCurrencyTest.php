<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\ProjectCurrency;
use PHPUnit\Framework\TestCase;

/**
 * A project gets its currency from the first cost that names one. Until
 * then the account language gives it, and a later cost in another
 * currency says so in its detail (owner, 2026-12-29, issue 4216).
 */
final class ProjectCurrencyTest extends TestCase
{
    public function testAProjectWithoutACurrencyReadsInTheCurrencyOfItsOwnersLanguage(): void
    {
        self::assertSame('EUR', $this->currency('de')->of($this->project()));
        self::assertSame('USD', $this->currency('en')->of($this->project()));
        self::assertSame('TRY', $this->currency('tr')->of($this->project()));
        self::assertSame('EUR', $this->currency(null)->of($this->project()), 'an account without a language');
        self::assertSame('EUR', (new ProjectCurrency($this->createStub(UserRepository::class), $this->createStub(ProjectRepository::class), $this->createStub(ProjectItemLogRepository::class)))->of($this->project()), 'an owner who is gone');
    }

    public function testTheProjectsOwnCurrencyComesBeforeTheLanguage(): void
    {
        self::assertSame('CHF', $this->currency('en')->of($this->project('CHF')));
    }

    public function testTheFirstCostThatNamesACurrencyGivesItToTheProject(): void
    {
        $project = $this->project();
        $currency = $this->currency('en');
        $cost = self::cost(['title' => 'Move to Hamburg', 'amount' => 2560], 'EUR');

        self::assertSame($cost, $currency->noted($project, $cost), 'the first cost is not marked: it sets the currency');
        self::assertSame('EUR', $currency->learns($project, $cost));
        self::assertSame('USD', $currency->of($project), 'until the cost is written, the account says it');
    }

    public function testACostWithoutACurrencyOrWithoutAnAmountGivesTheProjectNone(): void
    {
        $project = $this->project();
        $currency = $this->currency('de');

        self::assertNull($currency->learns($project, self::cost(['title' => 'Caterer', 'amount' => 500], null)));
        self::assertNull($currency->learns($project, self::cost(['title' => 'Caterer'], 'USD', ProjectBoardOp::UPDATE, 1)));
        self::assertNull($currency->learns($project, new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_TASK, null, 'stated', 'message', '', ['title' => 'Pay', 'amount' => 5], null, 'USD')));
    }

    public function testALaterCostDoesNotChangeTheProjectsCurrency(): void
    {
        self::assertNull($this->currency('de')->learns($this->project('EUR'), self::cost(['title' => 'Licence', 'amount' => 500], 'USD')));
    }

    public function testTheChangeTheProjectTookItsCurrencyWithSaysSoInItsLogRow(): void
    {
        self::assertNull(ProjectCurrency::logged(null, null));
        self::assertSame(['title' => 'Licence'], ProjectCurrency::logged(null, ['title' => 'Licence']));
        self::assertSame(['currencyLearned' => 'USD'], ProjectCurrency::logged('USD', null));
        self::assertSame(['title' => 'Licence', 'currencyLearned' => 'USD'], ProjectCurrency::logged('USD', ['title' => 'Licence']));
    }

    public function testUndoingThatChangeTakesTheCurrencyBackUnlessAnotherOneWasSetSince(): void
    {
        $currency = $this->currency('de');
        $taken = $this->project('USD');
        $currency->forget($taken, self::logRow(['title' => 'Licence', 'currencyLearned' => 'USD']), 7, 9002);
        self::assertNull($taken->getCurrency());

        $picked = $this->project('CHF');
        $currency->forget($picked, self::logRow(['currencyLearned' => 'USD']), 7, 9002);
        self::assertSame('CHF', $picked->getCurrency(), 'the person picked another currency since');

        $other = $this->project('USD');
        $currency->forget($other, self::logRow(['title' => 'Licence']), 7, 9002);
        $currency->forget($other, self::logRow(null), 7, 9002);
        self::assertSame('USD', $other->getCurrency(), 'the undone change gave the project no currency');
    }

    public function testUndoingThatChangeLeavesTheCurrencyWhenOthersWroteInTheProjectAfterIt(): void
    {
        $logs = $this->createMock(ProjectItemLogRepository::class);
        $logs->expects(self::once())->method('othersWroteAfter')->with(0, 0, 7, 9002)->willReturn(true);
        $project = $this->project('USD');

        $this->currency('de', $logs)->forget($project, self::logRow(['currencyLearned' => 'USD']), 7, 9002);

        self::assertSame('USD', $project->getCurrency());
    }

    public function testTheCurrencyAChangeBroughtIsReadFromItsLogRow(): void
    {
        self::assertSame('USD', ProjectCurrency::learnedWith(['title' => 'Licence', 'currencyLearned' => 'USD']));
        self::assertNull(ProjectCurrency::learnedWith(['title' => 'Licence']));
        self::assertNull(ProjectCurrency::learnedWith(['currencyLearned' => 12]));
        self::assertNull(ProjectCurrency::learnedWith(null));
    }

    /**
     * The row is held and the project read again first, then the log
     * forgets that the currency was learned, then the pick is set, on the
     * project that was held.
     */
    public function testAPickHoldsTheProjectAndTakesTheLearnedNoteOutOfTheLog(): void
    {
        $steps = [];
        $held = $this->project('CHF');
        $projects = $this->createStub(ProjectRepository::class);
        $projects->method('held')->willReturnCallback(static function () use (&$steps, $held): Project {
            $steps[] = 'hold';

            return $held;
        });
        $logs = $this->createStub(ProjectItemLogRepository::class);
        $logs->method('withoutNote')->willReturnCallback(static function (int $projectId, string $key) use (&$steps, $held): void {
            $steps[] = 'without '.$key.' while '.$held->getCurrency();
        });

        $picked = (new ProjectCurrency($this->createStub(UserRepository::class), $projects, $logs))->pick($this->project('EUR'), 'USD');

        self::assertSame(['hold', 'without currencyLearned while CHF'], $steps);
        self::assertSame($held, $picked);
        self::assertSame('USD', $held->getCurrency());
    }

    /**
     * A writer goes on with the project its repository holds: the one the
     * entity manager manages, read again. A project that is gone leaves
     * the writer with the one it was handed.
     */
    public function testAWriterGoesOnWithTheProjectItsRepositoryHolds(): void
    {
        $handed = $this->project('USD');
        $stored = $this->project('CHF');
        $projects = $this->createStub(ProjectRepository::class);
        $projects->method('held')->willReturn($stored, null);
        $currency = new ProjectCurrency($this->createStub(UserRepository::class), $projects, $this->createStub(ProjectItemLogRepository::class));

        self::assertSame($stored, $currency->hold($handed));
        self::assertSame($handed, $currency->hold($handed));
        self::assertSame('USD', $handed->getCurrency(), 'no setter runs on the way');
    }

    public function testACostInAnotherCurrencyNamesItInItsDetail(): void
    {
        $currency = $this->currency('de');
        $project = $this->project('EUR');

        self::assertSame('USD', $currency->noted($project, self::cost(['title' => 'Licence', 'amount' => 500], 'USD'))->fields['detail']);
        self::assertSame(
            ['title' => 'Licence', 'amount' => 500, 'detail' => 'USD · Offer of 12 March'],
            $currency->noted($project, self::cost(['title' => 'Licence', 'amount' => 500, 'detail' => 'Offer of 12 March'], 'USD'))->fields,
        );
    }

    public function testACostInTheProjectsCurrencyOrWithoutOneIsLeftAsItIs(): void
    {
        $currency = $this->currency('de');
        $project = $this->project('EUR');
        $same = self::cost(['title' => 'Kitchen', 'amount' => 8400], 'EUR');
        $none = self::cost(['title' => 'Caterer', 'amount' => 500], null);
        $task = new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_TASK, null, 'stated', 'message', '', ['title' => 'Pay', 'detail' => 'USD · by Friday'], null, null);

        self::assertSame($same, $currency->noted($project, $same));
        self::assertSame($none, $currency->noted($project, $none));
        self::assertSame($task, $currency->noted($project, $task), 'only a cost has a currency');
    }

    public function testANewAmountInAnotherCurrencyMovesTheItemToThatCurrencyAndKeepsItsText(): void
    {
        $currency = $this->currency('de');
        $project = $this->project('EUR');
        $item = self::item('Offer of 12 March');
        $news = self::cost(['amount' => 600], 'USD', ProjectBoardOp::UPDATE, 1);

        self::assertTrue($currency->changes($project, $news, $item));
        self::assertSame(['amount' => 600, 'detail' => 'USD · Offer of 12 March'], $currency->noted($project, $news, $item)->fields);
    }

    public function testANewAmountInTheProjectsCurrencyTakesTheOtherCurrencyOffTheItem(): void
    {
        $currency = $this->currency('de');
        $project = $this->project('EUR');
        $item = self::item('USD · Offer of 12 March');
        $news = self::cost(['amount' => 550], 'EUR', ProjectBoardOp::UPDATE, 1);

        self::assertTrue($currency->changes($project, $news, $item));
        self::assertSame(['amount' => 550, 'detail' => 'Offer of 12 March'], $currency->noted($project, $news, $item)->fields);
    }

    public function testAnItemKeepsTheCurrencyItNamesWhenTheProjectIsInItToo(): void
    {
        $currency = $this->currency('de');
        // The project was moved to USD for a while: back in EUR, the cost must still read in USD.
        $project = $this->project('USD');
        $item = self::item('USD · Offer of 12 March');
        $amount = self::cost(['amount' => 700], 'USD', ProjectBoardOp::UPDATE, 1);
        $both = self::cost(['amount' => 700, 'detail' => 'Offer of 2 April'], 'USD', ProjectBoardOp::UPDATE, 1);

        self::assertFalse($currency->changes($project, $amount, $item));
        self::assertSame($amount, $currency->noted($project, $amount, $item));
        self::assertSame(['amount' => 700, 'detail' => 'USD · Offer of 2 April'], $currency->noted($project, $both, $item)->fields);
    }

    public function testNewsWithoutACurrencyLeavesTheItemInTheCurrencyItHas(): void
    {
        $currency = $this->currency('de');
        $project = $this->project('EUR');
        $item = self::item('USD · Offer of 12 March');
        $amount = self::cost(['amount' => 650], null, ProjectBoardOp::UPDATE, 1);
        $text = self::cost(['detail' => 'Offer of 2 April'], null, ProjectBoardOp::UPDATE, 1);
        $title = self::cost(['title' => 'Licence, two seats'], 'CHF', ProjectBoardOp::UPDATE, 1);

        self::assertFalse($currency->changes($project, $amount, $item));
        self::assertSame($amount, $currency->noted($project, $amount, $item));
        self::assertSame(['detail' => 'USD · Offer of 2 April'], $currency->noted($project, $text, $item)->fields, 'a new text keeps the code');
        self::assertSame($title, $currency->noted($project, $title, $item), 'a currency without an amount says nothing');
        self::assertFalse($currency->changes($project, $title, $item));
    }

    public function testInAProjectWithoutACurrencyTheItemReadsInTheAccountsCurrency(): void
    {
        $currency = $this->currency('de');
        $project = $this->project();
        $item = self::item('Offer of 12 March');
        $news = self::cost(['amount' => 600], 'USD', ProjectBoardOp::UPDATE, 1);
        $same = self::cost(['amount' => 600], 'EUR', ProjectBoardOp::UPDATE, 1);

        self::assertTrue($currency->changes($project, $news, $item), 'the item reads in EUR: a question would show 600 and no currency');
        self::assertFalse($currency->changes($project, $same, $item));
        self::assertSame($news, $currency->noted($project, $news, $item), 'written, it gives the project its currency and is not marked');
        self::assertSame('USD', $currency->learns($project, $news));
    }

    public function testNewsAboutAnItemOfAnotherKindIsLeftAsItIs(): void
    {
        $task = new ProjectItem('uuid', 1, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN, 'Pay the licence', ProjectItem::SOURCE_MESSAGE, 1);
        $news = self::cost(['amount' => 600], 'USD', ProjectBoardOp::UPDATE, 1);

        self::assertSame($news, $this->currency('de')->noted($this->project('EUR'), $news, $task));
    }

    public function testOneCostReadsInItsOwnCurrencyOrInTheProjects(): void
    {
        self::assertSame('USD', ProjectCurrency::ofItem(self::item('USD · Offer of 12 March'), 'EUR'));
        self::assertSame('EUR', ProjectCurrency::ofItem(self::item('Offer of 12 March'), 'EUR'));
        self::assertSame('EUR', ProjectCurrency::ofItem(self::item(null), 'EUR'));
    }

    /**
     * @param array<string, mixed>|null $before
     */
    private static function logRow(?array $before): ProjectItemLog
    {
        return new ProjectItemLog(1, 2, ProjectItemLog::ACTION_UPDATED, $before, 7, null);
    }

    private function currency(?string $language, ?ProjectItemLogRepository $logs = null): ProjectCurrency
    {
        $owner = new User();
        if (null !== $language) {
            $owner->setUserDetails(['language' => $language]);
        }
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($owner);

        return new ProjectCurrency($users, $this->createStub(ProjectRepository::class), $logs ?? $this->createStub(ProjectItemLogRepository::class));
    }

    private function project(?string $currency = null): Project
    {
        $project = new Project(7, 'Kitchen', 'u-1', 'project:u-1');
        if (null !== $currency) {
            $project->setCurrency($currency);
        }

        return $project;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function cost(array $fields, ?string $currency, string $op = ProjectBoardOp::ADD, ?int $ref = null): ProjectBoardOp
    {
        return new ProjectBoardOp($op, ProjectItem::KIND_COST, $ref, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, '', $fields, null, $currency);
    }

    private static function item(?string $detail): ProjectItem
    {
        $item = new ProjectItem('uuid', 1, ProjectItem::KIND_COST, ProjectItem::STATE_OPEN, 'Licence', ProjectItem::SOURCE_MESSAGE, 1);
        $item->setDetail($detail);
        $item->setAmount('500.00');

        return $item;
    }
}
