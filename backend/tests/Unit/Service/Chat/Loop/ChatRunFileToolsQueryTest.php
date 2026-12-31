<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Messages\Tools\AnalyzeImageTool;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Repository\ChatFileRepository;
use App\Service\Chat\Loop\ChatRunFileTools;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\ReadingNote;
use App\Service\Project\Table\TableCounter;
use App\Service\Project\Table\TableFileCounts;
use App\Service\Project\Table\TableQuery;
use App\Service\Project\Table\TableTextReader;
use PHPUnit\Framework\TestCase;

/**
 * `query_table` computes a question about a table file of the chat over
 * every row (§0 #211, PJ87): only a file the run may read, only when the
 * server holds the whole file, and one sheet at a time.
 */
final class ChatRunFileToolsQueryTest extends TestCase
{
    private const USER = 7;
    private const CHAT = 11;

    public function testACountTheOverviewDoesNotListIsComputedOverTheWholeFile(): void
    {
        $result = $this->query($this->customers(), ['filters' => [
            ['column' => 'Status', 'op' => '=', 'value' => 'active'],
            ['column' => 'Number', 'op' => '>', 'value' => '0900'],
        ]]);

        self::assertFalse($result->failed);
        self::assertStringStartsWith("File: customers.csv\nfile_id: 22\n\n", $result->text);
        self::assertStringContainsString('over every row of the table (2000 rows)', $result->text);
        self::assertStringContainsString('Rows that match: 71', $result->text);
    }

    public function testAFileOutsideTheChatIsNotReached(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn(null);

        $result = $this->tools($files)->run($this->scope(), $this->state(), ChatRunFileTools::QUERY_TABLE, ['file_id' => 22]);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunFileTools::NOT_IN_CHAT, $result->text);
    }

    public function testAFileTheServerHoldsOnlyInPartIsNotComputed(): void
    {
        $text = ReadingNote::partial(10, 4)."\n\nName,Status\nAnna,yes\nBen,no\nCleo,yes";

        $result = $this->query($this->file(30, 'guests.csv', $text), []);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunFileTools::ONLY_PART, $result->text);
    }

    public function testAFileWithUncalculatedFormulasIsNotComputed(): void
    {
        $text = ReadingNote::formulasNotCalculated()."\n\n## Guests\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Name | Fee |\n| 2 | Anna | =C2*2 |\n| 3 | Ben | =C3*2 |";

        $result = $this->query($this->file(32, 'guests.xlsx', $text, 'xlsx'), []);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunFileTools::NOT_CALCULATED, $result->text);
    }

    public function testACutSheetIsNotComputed(): void
    {
        $text = "## Guests\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Name | Status |\n| 2 | Anna | yes |\n| 3 | Ben | no |\n\n_4500 more rows_";

        $result = $this->query($this->file(31, 'guests.xlsx', $text, 'xlsx'), []);

        self::assertSame(ChatRunFileTools::ONLY_PART, $result->text);
    }

    public function testAFileWithSeveralSheetsAsksForOne(): void
    {
        $file = $this->file(32, 'party.xlsx', "## Guests\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Name | Status |\n| 2 | Anna | yes |\n| 3 | Ben | no |\n\n"
            ."## Budget\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Item | Cost |\n| 2 | Cake | 80 |\n| 3 | Room | 400 |", 'xlsx');

        $asked = $this->query($file, []);
        $budget = $this->query($file, ['sheet' => 'budget', 'measure' => 'sum', 'column' => 'Cost']);

        self::assertTrue($asked->failed);
        self::assertSame(sprintf(ChatRunFileTools::WHICH_SHEET, '"Guests", "Budget"'), $asked->text);
        self::assertStringContainsString('sheet Budget', $budget->text);
        self::assertStringContainsString('Sum of Cost: 480 (2 numbers)', $budget->text);
        self::assertSame(sprintf(ChatRunFileTools::NO_SUCH_SHEET, 'Summary', '"Guests", "Budget"'), $this->query($file, ['sheet' => 'Summary'])->text);
    }

    public function testASheetNameIsNotHeldAgainstAPlainTableButAgainstAWorkbook(): void
    {
        $workbook = $this->file(34, 'guests.xlsx', "## Guests\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Name | Status |\n| 2 | Anna | yes |\n| 3 | Ben | no |", 'xlsx');

        self::assertStringContainsString('Rows that match: 2000', $this->query($this->customers(), ['sheet' => 'Sheet1'])->text);
        self::assertSame(sprintf(ChatRunFileTools::NO_SUCH_SHEET, 'Summary', '"Guests"'), $this->query($workbook, ['sheet' => 'Summary'])->text, 'the sheet asked for is not answered from another one');
        self::assertStringContainsString('Rows that match: 2', $this->query($workbook, [])->text);
    }

    public function testADocumentThatIsNoTableIsRefused(): void
    {
        $result = $this->query($this->file(33, 'letter.pdf', 'Dear Anna, thank you for coming.', 'pdf'), []);

        self::assertSame(ChatRunFileTools::NO_TABLE, $result->text);
    }

    public function testARefusedQuestionSaysWhy(): void
    {
        $result = $this->query($this->customers(), ['filters' => [['column' => 'Region', 'op' => '=', 'value' => 'north']]]);

        self::assertTrue($result->failed);
        self::assertStringContainsString('There is no column "Region"', $result->text);
    }

    public function testTheToolIsOfferedOnlyWithTheServerThatComputesIt(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $names = static fn (ChatRunFileTools $tools, ChatRunScope $scope): array => array_map(static fn (array $d): string => (string) $d['function']['name'], $tools->declarations($scope));

        self::assertContains(ChatRunFileTools::QUERY_TABLE, $names($this->tools($files), $this->scope()));
        self::assertNotContains(ChatRunFileTools::QUERY_TABLE, $names($this->tools($files, false), $this->scope()));
        self::assertSame(ChatRunFileTools::NO_QUERY, $this->tools($files, false)->run($this->scope(), $this->state(), ChatRunFileTools::QUERY_TABLE, ['file_id' => 22])->text);
    }

    private function customers(): File
    {
        $lines = ['Customer,Number,Status,Organic'];
        for ($i = 0; $i < 2_000; ++$i) {
            $lines[] = implode(',', [sprintf('Customer %04d', $i), sprintf('%04d', $i), $i < 972 ? 'active' : 'inactive', $i < 309 || ($i >= 972 && $i < 1_200) ? 'yes' : 'no']);
        }

        return $this->file(22, 'customers.csv', implode("\n", $lines));
    }

    /** @param array<string, mixed> $args */
    private function query(File $file, array $args): ChatToolResult
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($file);

        return $this->tools($files)->run($this->scope(), $this->state(), ChatRunFileTools::QUERY_TABLE, ['file_id' => $file->getId(), ...$args]);
    }

    private function tools(ChatFileRepository $files, bool $computes = true): ChatRunFileTools
    {
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('normalizeRelativePath')->willReturnArgument(0);

        return new ChatRunFileTools($files, $catalog, $this->createStub(AnalyzeImageTool::class), null, new TableFileCounts(new TableTextReader(), new TableCounter()), $computes ? new TableQuery() : null);
    }

    private function file(int $id, string $name, string $text, string $type = 'csv'): File
    {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn($id);
        $file->method('getFileName')->willReturn($name);
        $file->method('getFileType')->willReturn($type);
        $file->method('getFilePath')->willReturn('chat/'.$name);
        $file->method('getSource')->willReturn('web_upload');
        $file->method('getFileText')->willReturn($text);
        $file->method('getCreatedAt')->willReturn(1_795_000_000);

        return $file;
    }

    private function scope(): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT);

        return new ChatRunScope($user, $chat, null);
    }

    private function state(): ChatRunState
    {
        return new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER, self::CHAT, null, null, null, 'de', '', [], 1);
    }
}
