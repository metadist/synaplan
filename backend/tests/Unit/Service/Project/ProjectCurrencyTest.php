<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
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
        self::assertSame('EUR', (new ProjectCurrency($this->createStub(UserRepository::class)))->of($this->project()), 'an owner who is gone');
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
        $currency->learn($project, $cost);

        self::assertSame('EUR', $project->getCurrency());
        self::assertSame('EUR', $currency->of($project));
    }

    public function testACostWithoutACurrencyOrWithoutAnAmountGivesTheProjectNone(): void
    {
        $project = $this->project();
        $currency = $this->currency('de');

        $currency->learn($project, self::cost(['title' => 'Caterer', 'amount' => 500], null));
        $currency->learn($project, self::cost(['title' => 'Caterer'], 'USD', ProjectBoardOp::UPDATE, 1));
        $currency->learn($project, new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_TASK, null, 'stated', 'message', '', ['title' => 'Pay', 'amount' => 5], null, 'USD'));

        self::assertNull($project->getCurrency());
    }

    public function testALaterCostDoesNotChangeTheProjectsCurrency(): void
    {
        $project = $this->project('EUR');

        $this->currency('de')->learn($project, self::cost(['title' => 'Licence', 'amount' => 500], 'USD'));

        self::assertSame('EUR', $project->getCurrency());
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

    public function testInAProjectWithoutACurrencyAnAmountWithOneChangesNothingOnTheItem(): void
    {
        $currency = $this->currency('de');
        $project = $this->project();
        $item = self::item('Offer of 12 March');
        $news = self::cost(['amount' => 600], 'USD', ProjectBoardOp::UPDATE, 1);

        self::assertFalse($currency->changes($project, $news, $item), 'nobody said yet which currency the item is in');
        self::assertSame($news, $currency->noted($project, $news, $item));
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

    private function currency(?string $language): ProjectCurrency
    {
        $owner = new User();
        if (null !== $language) {
            $owner->setUserDetails(['language' => $language]);
        }
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($owner);

        return new ProjectCurrency($users);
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
