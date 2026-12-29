<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Board\ProjectBoardFileWriter;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\ProjectPresenter;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The costs of a project have a currency (issue 4216; owner, 2026-12-29):
 * the one the first cost names, in a file or in a message. Until then the
 * account language gives it. A later cost in another currency keeps its
 * amount and names its currency in its detail.
 */
final class ProjectCostCurrencyTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const QUESTION = 9001;
    private const ANSWER = 9002;

    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-currency');
        $this->owner->setUserDetails(['language' => 'en']);
        $this->em->flush();
        $this->project = $this->newProject($this->owner);
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testANewProjectReadsInTheCurrencyOfTheAccountLanguageAndStoresNone(): void
    {
        self::assertSame('USD', $this->shown());
        self::assertNull($this->stored());

        $this->owner->setUserDetails(['language' => 'de']);
        $this->em->flush();

        self::assertSame('EUR', $this->shown());
    }

    public function testTheOfferInAFileGivesTheProjectItsCurrency(): void
    {
        $changes = $this->read('offer.pdf', [self::found('Move to Hamburg (Nordlicht)', 2560, 'EUR')]);

        self::assertSame(['proposed'], array_column($changes, 'action'));
        self::assertSame('EUR', $this->stored(), 'what waits for a yes already shows its currency');
        self::assertSame('EUR', $this->shown());
        $cost = $this->costs()['Move to Hamburg (Nordlicht)'];
        self::assertSame('2560.00', $cost->getAmount());
        self::assertNull($cost->getDetail(), 'a cost in the project\'s currency says nothing about it');
        self::assertNull($this->item($cost)['currency']);
    }

    public function testACostThePersonNamesInTheChatGivesTheProjectItsCurrency(): void
    {
        $changes = $this->say('The kitchen from Steinwerk costs 8400 CHF.', [
            self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF'),
        ]);

        self::assertSame(['added'], array_column($changes, 'action'));
        self::assertSame('CHF', $this->stored());
    }

    public function testACostWithoutACurrencyLeavesTheProjectAsItIs(): void
    {
        $this->say('The caterer costs 500.', [self::said('Caterer', 500, null, 'The caterer costs 500')]);

        self::assertCount(1, $this->costs());
        self::assertNull($this->stored());
        self::assertSame('USD', $this->shown());
    }

    public function testAProjectThatHasCostsAlreadyGetsItsCurrencyWithTheNextOne(): void
    {
        static::getContainer()->get(ProjectItemService::class)->createAll($this->project, (int) $this->owner->getId(), [
            ['kind' => 'cost', 'title' => 'Deposit', 'amount' => '300'],
        ]);
        self::assertNull($this->stored());

        $this->read('invoice.pdf', [self::found('Kitchen from Steinwerk', 8400, 'EUR')]);

        self::assertSame('EUR', $this->stored());
        self::assertNull($this->costs()['Deposit']->getDetail(), 'the costs that were there are not touched');
    }

    public function testALaterCostInAnotherCurrencyKeepsItsAmountAndNamesTheCurrency(): void
    {
        $this->read('offer.pdf', [self::found('Kitchen from Steinwerk', 8400, 'EUR')]);

        $this->read('licence.pdf', [
            self::found('Planning software', 500, 'USD', 'One year'),
            self::found('Delivery', 120, 'EUR'),
        ]);
        $this->say('The lamp from Zurich costs 90 CHF.', [self::said('Lamp from Zurich', 90, 'CHF', 'The lamp from Zurich costs 90 CHF')]);

        self::assertSame('EUR', $this->stored(), 'the first cost named it');
        $costs = $this->costs();
        self::assertSame(['500.00', 'USD · One year'], [$costs['Planning software']->getAmount(), $costs['Planning software']->getDetail()]);
        self::assertSame(['90.00', 'CHF'], [$costs['Lamp from Zurich']->getAmount(), $costs['Lamp from Zurich']->getDetail()]);
        self::assertNull($costs['Delivery']->getDetail());
        self::assertSame(['USD', 'CHF', null], [$this->item($costs['Planning software'])['currency'], $this->item($costs['Lamp from Zurich'])['currency'], $this->item($costs['Delivery'])['currency']]);
    }

    public function testTwoCurrenciesInOneFileAreSettledInTheOrderTheyStandThere(): void
    {
        $this->read('offers.pdf', [self::found('Kitchen from Steinwerk', 8400, 'EUR'), self::found('Planning software', 500, 'USD')]);

        self::assertSame('EUR', $this->stored());
        self::assertSame('USD', $this->costs()['Planning software']->getDetail());
    }

    public function testACostThatIsNotWrittenGivesTheProjectNoCurrency(): void
    {
        static::getContainer()->get(ProjectItemService::class)->createAll($this->project, (int) $this->owner->getId(), [
            ['kind' => 'cost', 'title' => 'Kitchen from Steinwerk', 'amount' => '8400'],
        ]);

        $file = $this->read('offer.pdf', [self::found('Kitchen from Steinwerk', 8400, 'EUR')]);
        $chat = $this->say('The kitchen from Steinwerk costs 8400 EUR.', [self::said('Kitchen from Steinwerk', 8400, 'EUR', 'The kitchen from Steinwerk costs 8400 EUR')]);

        self::assertSame([[], []], [$file, $chat], 'the board has it already');
        self::assertNull($this->stored());
    }

    public function testANewAmountInAnotherCurrencyIsWrittenWithItsCurrencyOnThePersonsPlainWord(): void
    {
        $this->pick('EUR');
        $cost = $this->cost('Planning software', '500', 'One year');

        $changes = $this->say('The planning software costs 650 USD now.', [
            self::news(1, 650, 'USD', 'The planning software costs 650 USD now'),
        ], [$cost]);

        self::assertSame(['updated'], array_column($changes, 'action'));
        $this->em->refresh($cost);
        self::assertSame(['650.00', 'USD · One year'], [$cost->getAmount(), $cost->getDetail()]);
        self::assertSame('EUR', $this->stored());
    }

    public function testANewAmountInAnotherCurrencyIsNotPutToThePersonAsAQuestion(): void
    {
        $this->pick('EUR');
        $cost = $this->cost('Planning software', '500', 'One year');

        $changes = $this->say('The planning software will probably cost 650 USD.', [
            self::news(1, 650, 'USD', 'The planning software will probably cost 650 USD', ProjectBoardOp::SAID_HEDGED),
        ], [$cost]);
        $same = $this->say('The planning software will probably cost 650.', [
            self::news(1, 650, null, 'The planning software will probably cost 650', ProjectBoardOp::SAID_HEDGED),
        ], [$cost]);

        self::assertSame([], $changes, 'the question would show 650 and no currency');
        self::assertSame(['suggested'], array_column($same, 'action'), 'the same amount without a currency is asked about as before');
        $this->em->refresh($cost);
        self::assertSame(['500.00', 'One year'], [$cost->getAmount(), $cost->getDetail()]);
    }

    public function testAQuestionToThePersonAndAYesToAProposalGiveTheProjectNoCurrency(): void
    {
        $cost = $this->cost('Planning software', '500', 'One year');
        $this->read('offer.pdf', [self::found('Kitchen from Steinwerk', 8400, null)]);
        $offer = $this->costs()['Kitchen from Steinwerk'];

        $asked = $this->say('The planning software will probably cost 650 USD.', [
            self::news(1, 650, 'USD', 'The planning software will probably cost 650 USD', ProjectBoardOp::SAID_HEDGED),
        ], [$cost]);
        $yes = $this->say('Yes, take the kitchen from Steinwerk for 8400 USD.', [
            self::news(1, 8400, 'USD', 'take the kitchen from Steinwerk for 8400 USD'),
        ], [$offer]);

        self::assertSame([['suggested'], ['accepted']], [array_column($asked, 'action'), array_column($yes, 'action')]);
        self::assertNull($this->stored(), 'neither wrote the amount the currency came with');
        $this->em->refresh($cost);
        self::assertSame('500.00', $cost->getAmount());
    }

    public function testAnAmountInAnotherCurrencyThanTheAccountsIsNotAQuestionEither(): void
    {
        // No currency of its own yet: the cost reads in USD, the currency of the English account.
        $cost = $this->cost('Planning software', '500', 'One year');

        $changes = $this->say('The planning software will probably cost 650 EUR.', [
            self::news(1, 650, 'EUR', 'The planning software will probably cost 650 EUR', ProjectBoardOp::SAID_HEDGED),
        ], [$cost]);

        self::assertSame([], $changes, 'a yes to "650" would lose the EUR');
        self::assertNull($this->stored());
    }

    public function testACurrencySetWhileTheModelWasAskedIsKept(): void
    {
        // The project was read before the model call; the person picked CHF meanwhile.
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTS SET BCURRENCY = ? WHERE BID = ?', ['CHF', $this->project->getId()]);
        self::assertNull($this->project->getCurrency());

        $this->read('offer.pdf', [self::found('Kitchen from Steinwerk', 8400, 'EUR')]);

        self::assertSame('CHF', $this->stored());
        self::assertSame('EUR', $this->costs()['Kitchen from Steinwerk']->getDetail(), 'the cost names its currency beside the project\'s');
    }

    public function testACurrencySetWhileTheChatWasAnsweredIsKept(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTS SET BCURRENCY = ? WHERE BID = ?', ['CHF', $this->project->getId()]);
        self::assertNull($this->project->getCurrency());

        $this->say('The lamp from Zurich costs 90 USD.', [self::said('Lamp from Zurich', 90, 'USD', 'The lamp from Zurich costs 90 USD')]);

        self::assertSame('CHF', $this->stored());
        self::assertSame('USD', $this->costs()['Lamp from Zurich']->getDetail());
    }

    public function testTheSameTitleAndAmountInAnotherCurrencyIsAnotherCost(): void
    {
        $this->pick('EUR');

        $first = $this->read('offers.pdf', [
            self::found('Licence', 500, 'EUR'),
            self::found('Licence', 500, 'USD'),
            self::found('Licence', 500, 'USD'),
        ]);
        $again = $this->read('offers-again.pdf', [
            self::found('Licence', 500, 'USD'),
            self::found('Licence', 500, null),
            self::found('Licence', 500, 'GBP'),
        ]);

        self::assertCount(2, $first, '500 EUR and 500 USD, the second USD is the same again');
        self::assertCount(1, $again, 'only the one in pounds is new');
        $details = array_map(
            static fn (ProjectItem $item): ?string => $item->getDetail(),
            static::getContainer()->get(ProjectItemRepository::class)->findBy(['projectId' => $this->project->getId(), 'kind' => ProjectItem::KIND_COST], ['id' => 'ASC']),
        );
        self::assertSame([null, 'USD', 'GBP'], $details);
    }

    public function testBeforeTheProjectHasACurrencyTheSameCostIsNotProposedTwice(): void
    {
        $this->cost('Licence', '500', null);

        self::assertSame([], $this->read('offer.pdf', [self::found('Licence', 500, 'USD')]), 'nobody said which currency the 500 on the board is in');
        self::assertNull($this->stored());
    }

    /**
     * The cost on the board names USD in its detail, from the time the
     * project had another currency. The project has none now, so the cost
     * the file brings is not marked, and the currency the file named is
     * what the two are compared by.
     */
    public function testBeforeTheProjectHasACurrencyACostThatNamesTheSameCurrencyIsNotProposedTwice(): void
    {
        $this->cost('Licence', '500', 'USD · Offer of 12 March');

        self::assertSame([], $this->read('offer.pdf', [self::found('Licence', 500, 'USD')]));
        self::assertCount(1, $this->read('offer-eur.pdf', [self::found('Licence', 500, 'EUR')]), 'the same in euros is another cost');
    }

    /**
     * This writer loaded the project with USD. Somebody cleared the
     * currency while the model was asked, and a cost that is on the board
     * already names USD again. The project is read again with its row
     * held, so setting USD is a change and is written: compared with what
     * the writer loaded it would be none.
     */
    public function testACurrencyClearedWhileTheModelWasAskedIsLearnedAgain(): void
    {
        $this->pick('USD');
        $cost = $this->cost('Planning software', '500', null);
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTS SET BCURRENCY = NULL WHERE BID = ?', [$this->project->getId()]);
        self::assertSame('USD', $this->project->getCurrency());

        $changes = $this->say('The planning software costs 650 USD now.', [self::news(1, 650, 'USD', 'The planning software costs 650 USD now')], [$cost]);

        self::assertSame(['updated'], array_column($changes, 'action'));
        self::assertSame('USD', $this->stored());
        self::assertNull($this->costs()['Planning software']->getDetail(), 'in the project\'s currency, so without a mark');
    }

    /**
     * The writer was handed a project the entity manager does not manage
     * any more. What it learns goes to the project the entity manager has
     * now, so it is stored.
     */
    public function testAWriterHandedAProjectThatIsNoLongerManagedStillStoresTheCurrency(): void
    {
        $this->em->clear();
        self::assertFalse($this->em->contains($this->project));

        $this->say('The lamp from Zurich costs 90 CHF.', [self::said('Lamp from Zurich', 90, 'CHF', 'The lamp from Zurich costs 90 CHF')]);

        self::assertSame('CHF', $this->stored());
    }

    /**
     * Holding the project is no edit of it: an answer or a file that
     * leaves the currency as it is does not move the project up the list.
     */
    public function testAWriteThatLeavesTheCurrencyDoesNotTouchTheProject(): void
    {
        $this->pick('EUR');
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTS SET BUPDATED = ? WHERE BID = ?', ['2026-01-02 03:04:05', $this->project->getId()]);
        $this->em->refresh($this->project);

        $this->say('The lamp costs 90.', [self::said('Lamp', 90, null, 'The lamp costs 90')]);
        $this->read('offer.pdf', [self::found('Kitchen from Steinwerk', 8400, 'USD')]);
        $this->read('empty.pdf', []);

        self::assertCount(2, $this->costs());
        self::assertSame('2026-01-02 03:04:05', $this->em->getConnection()->fetchOne('SELECT BUPDATED FROM BPROJECTS WHERE BID = ?', [$this->project->getId()]));
    }

    private function shown(): string
    {
        return (string) static::getContainer()->get(ProjectPresenter::class)->project($this->project)['currency'];
    }

    /** The person picks a currency on the project page. */
    private function pick(string $currency): void
    {
        $this->project->setCurrency($currency);
        $this->em->flush();
    }

    private function stored(): ?string
    {
        $stored = $this->em->getConnection()->fetchOne('SELECT BCURRENCY FROM BPROJECTS WHERE BID = ?', [$this->project->getId()]);

        return \is_string($stored) ? $stored : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(ProjectItem $item): array
    {
        return static::getContainer()->get(ProjectItemPresenter::class)->item($item, (int) $this->owner->getId());
    }

    /**
     * @return array<string, ProjectItem> the costs of the project by title
     */
    private function costs(): array
    {
        $costs = [];
        foreach (static::getContainer()->get(ProjectItemRepository::class)->findBy(['projectId' => $this->project->getId(), 'kind' => ProjectItem::KIND_COST]) as $item) {
            $costs[$item->getTitle()] = $item;
        }

        return $costs;
    }

    private function cost(string $title, string $amount, ?string $detail): ProjectItem
    {
        $created = static::getContainer()->get(ProjectItemService::class)->createAll($this->project, (int) $this->owner->getId(), [
            ['kind' => 'cost', 'title' => $title, 'amount' => $amount, 'detail' => $detail],
        ]);

        return $created[0];
    }

    /**
     * @param list<ProjectBoardOp> $ops
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    private function read(string $fileName, array $ops): array
    {
        $file = $this->newProjectFile($this->project, $fileName);

        return static::getContainer()->get(ProjectBoardFileWriter::class)->propose($this->project, (int) $this->owner->getId(), (int) $file->getId(), $ops, 0, new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * @param list<ProjectBoardOp> $ops
     * @param list<ProjectItem>    $listed
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    private function say(string $message, array $ops, array $listed = []): array
    {
        return static::getContainer()->get(ProjectBoardWriter::class)->write($this->project, (int) $this->owner->getId(), $message, self::QUESTION, self::ANSWER, $ops, $listed);
    }

    private static function found(string $title, int $amount, ?string $currency, ?string $detail = null): ProjectBoardOp
    {
        $fields = ['title' => $title, 'amount' => $amount, 'estimated' => true];

        return new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_COST, null, ProjectBoardOp::SAID_DERIVED, ProjectBoardOp::FROM_FILE, '', null === $detail ? $fields : [...$fields, 'detail' => $detail], null, $currency);
    }

    private static function said(string $title, int $amount, ?string $currency, string $quote): ProjectBoardOp
    {
        return new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_COST, null, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, $quote, ['title' => $title, 'amount' => $amount], null, $currency);
    }

    private static function news(int $ref, int $amount, ?string $currency, string $quote, string $said = ProjectBoardOp::SAID_STATED): ProjectBoardOp
    {
        return new ProjectBoardOp(ProjectBoardOp::UPDATE, ProjectItem::KIND_COST, $ref, $said, ProjectBoardOp::FROM_MESSAGE, $quote, ['amount' => $amount], null, $currency);
    }
}
