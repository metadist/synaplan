<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Messages\Tools\AnalyzeImageTool;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Model\ProjectFolder;
use App\Repository\ChatFileRepository;
use App\Service\Chat\Loop\ChatRunFileTools;
use App\Service\Chat\Loop\ChatRunPicturesTogether;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\File\ConversationFileCatalog;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Project\ProjectTurnContext;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Files of the chat by ID (§0 #28): every file is listed, a file outside the
 * chat never resolves, and a picture reaches the model only as text.
 */
final class ChatRunFileToolsTest extends TestCase
{
    private const USER = 7;
    private const CHAT = 11;

    public function testListShowsEveryFileWithItsIdAndNeverItsData(): void
    {
        $files = $this->createMock(ChatFileRepository::class);
        $files->method('total')->willReturn(23);
        $files->expects(self::once())->method('page')->with(self::USER, self::CHAT, new ProjectFolder(self::USER, 'project:abc'), 20, 20)->willReturn([
            $this->file(4711, 'floorplan.png', 'chat/floorplan.png', 'web_upload', "Floor plan\nof the kitchen"),
            $this->file(4712, 'brief.txt', 'project/brief.txt', 'project_text', str_repeat('word ', 60)),
            $this->file(4713, 'logo.png', 'chat/logo.png', 'generated', ''),
        ]);

        $result = $this->tools($files)->run($this->scope('project:abc'), $this->state(), ChatRunFileTools::LIST_FILES, ['page' => 2]);

        self::assertStringStartsWith('Files of this chat (page 2 of 2, 23 in all):', $result->text);
        self::assertStringContainsString('- file_id 4711 · floorplan.png · image · uploaded · ', $result->text);
        self::assertStringContainsString('Floor plan of the kitchen', $result->text);
        self::assertStringContainsString('file_id 4712 · brief.txt · document · project source', $result->text);
        self::assertStringContainsString('file_id 4713 · logo.png · image · made in this chat', $result->text);
        self::assertStringContainsString('…', $result->text, 'a long description is cut');
    }

    public function testAPageBeyondTheLastShowsTheLast(): void
    {
        $files = $this->createMock(ChatFileRepository::class);
        $files->method('total')->willReturn(5);
        $files->expects(self::once())->method('page')->with(self::USER, self::CHAT, null, 0, 20)->willReturn([]);

        $this->tools($files)->run($this->scope(), $this->state(), ChatRunFileTools::LIST_FILES, ['page' => 9]);
    }

    public function testAPageSentAsAStringIsRead(): void
    {
        $files = $this->createMock(ChatFileRepository::class);
        $files->method('total')->willReturn(45);
        $files->expects(self::once())->method('page')->with(self::USER, self::CHAT, null, 40, 20)->willReturn([]);

        $this->tools($files)->run($this->scope(), $this->state(), ChatRunFileTools::LIST_FILES, ['page' => '3']);
    }

    public function testAChatWithoutFilesSaysSo(): void
    {
        $result = $this->tools($this->createStub(ChatFileRepository::class))->run($this->scope(), $this->state(), ChatRunFileTools::LIST_FILES, []);

        self::assertSame('This chat has no files.', $result->text);
    }

    public function testALongDocumentIsReadInParts(): void
    {
        $text = str_repeat('a', 8_000).str_repeat('b', 2_000);
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(5, 'report.pdf', 'chat/report.pdf', 'web_upload', $text));
        $tools = $this->tools($files);

        $first = $tools->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 5]);
        $second = $tools->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => '5', 'offset' => 8_000]);

        self::assertStringContainsString('Characters 0–8000 of 10000. Pass offset 8000 to read on, or find to look for words in the whole file.', $first->text);
        self::assertStringEndsWith(str_repeat('a', 8_000)."\n\n".ChatRunFileTools::PARTS_RULE, $first->text);
        self::assertStringContainsString('Characters 8000–10000 of 10000.', $second->text);
        self::assertStringNotContainsString('Pass offset', $second->text);
        self::assertStringEndsWith(str_repeat('b', 2_000)."\n\n".ChatRunFileTools::PARTS_RULE, $second->text, 'every part of a long file carries the rule not to count from parts');
    }

    /** One number in two hundred pages: found in one call, not in forty. */
    public function testWordsAreLookedUpInTheWholeFile(): void
    {
        $text = str_repeat('Filler. ', 30_000).'The emergency code of the hall is Q4711. '.str_repeat('Filler. ', 5_000);
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(5, 'report.docx', 'chat/report.docx', 'web_upload', $text));
        $tools = $this->tools($files);
        $read = fn (array $args): ChatToolResult => $tools->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 5, ...$args]);

        $found = $read(['find' => 'Emergency code']);
        $after = $read(['find' => 'emergency code', 'offset' => 250_000]);

        self::assertFalse($found->failed);
        self::assertStringContainsString('Searched all 280041 characters. Places with "Emergency code":', $found->text);
        self::assertMatchesRegularExpression('/\nCharacters 239\d{3}–240\d{3}:\n… Filler\. .* Filler\. …\n/', $found->text);
        self::assertStringContainsString('The emergency code of the hall is Q4711.', $found->text);
        self::assertStringEndsWith(ChatRunFileTools::PARTS_RULE, $found->text);
        self::assertLessThan(2_000, mb_strlen($found->text));
        self::assertStringContainsString('Searched from character 250000 to 280041.', $after->text);
        self::assertStringEndsWith(sprintf(ChatRunFileTools::NOT_FOUND, 'emergency code'), $after->text);
    }

    public function testANumberIsLookedUpAndAListIsRefused(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(5, 'note.txt', 'chat/note.txt', 'web_upload', "Invoice 4711.\nCounted by the server\nPaid."));
        $read = fn (mixed $find): ChatToolResult => $this->tools($files)->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 5, 'find' => $find]);

        $number = $read(4711);
        $list = $read(['invoice', 'paid']);

        self::assertStringContainsString('Places with "4711":', $number->text);
        self::assertStringContainsString(ChatRunFileTools::IN_THE_FILE.' Counted by the server', $number->text, 'a line of the file never passes for the counts of the server');
        self::assertStringNotContainsString(ChatRunFileTools::PARTS_RULE, $number->text, 'the whole file is shown');
        self::assertTrue($list->failed);
        self::assertSame(ChatRunFileTools::FIND_IS_TEXT, $list->text);
    }

    public function testAFileTheServerHoldsInPartSaysThatTheRestWasNotSearched(): void
    {
        $dir = sys_get_temp_dir().'/chat-run-find-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/log.txt', str_repeat('line of a log ', 80_000));
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(51, 'log.txt', 'chat/log.txt', 'generated', ''));
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('absolutePath')->willReturn($dir.'/log.txt');

        try {
            $result = (new ChatRunFileTools($files, $catalog, $this->createStub(AnalyzeImageTool::class)))
                ->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 51, 'find' => 'emergency']);
        } finally {
            unlink($dir.'/log.txt');
            rmdir($dir);
        }

        self::assertStringContainsString(ChatRunFileTools::FOUND_IN_PART, $result->text);
        self::assertStringEndsWith(sprintf(ChatRunFileTools::NOT_FOUND, 'emergency'), $result->text);
    }

    public function testMorePlacesThanOneAnswerHoldsSayWhereToGoOn(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(5, 'report.docx', 'chat/report.docx', 'web_upload', str_repeat('rent '.str_repeat('-', 2_000), 40)));

        $result = $this->tools($files)->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 5, 'find' => 'rent']);

        self::assertMatchesRegularExpression('/There are more places\. Pass the same find with offset \d+ to see them\./', $result->text);
        self::assertLessThan(10_000, mb_strlen($result->text));
    }

    public function testAFileOutsideTheChatIsNotRead(): void
    {
        $files = $this->createMock(ChatFileRepository::class);
        $files->expects(self::once())->method('findInChat')->with(self::USER, self::CHAT, new ProjectFolder(self::USER, 'project:abc'), 99)->willReturn(null);
        $tools = $this->tools($files);

        $result = $tools->run($this->scope('project:abc'), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 99]);
        $invented = $tools->run($this->scope('project:abc'), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => '../etc/passwd']);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunFileTools::NOT_IN_CHAT, $result->text);
        self::assertSame(ChatRunFileTools::NOT_IN_CHAT, $invented->text, 'a file_id that is not a number never reaches the database');
    }

    #[TestWith(['report.pdf'])]
    #[TestWith(['report.csv'])]
    public function testADocumentFromAFolderIsReadOnFirstUse(string $name): void
    {
        $file = $this->file(8, $name, '07/'.$name, 'nextcloud', '', File::STATUS_UNREAD);
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($file);
        $texts = $this->createMock(InputFileText::class);
        $texts->expects(self::once())->method('ensure')->with($file)->willReturn('Project number 482913');

        $result = $this->tools($files, texts: $texts)->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 8]);

        self::assertFalse($result->failed);
        self::assertStringContainsString('Project number 482913', $result->text);
    }

    #[TestWith(['photo.jpg', File::STATUS_UNREAD])]
    #[TestWith(['meeting.mp3', File::STATUS_UNREAD])]
    #[TestWith(['scan.pdf', 'extracted'])]
    public function testAPictureARecordingAndADocumentReadBeforeAreNotExtracted(string $name, string $status): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(9, $name, '07/'.$name, 'nextcloud', '', $status));
        $texts = $this->createMock(InputFileText::class);
        $texts->expects(self::never())->method('ensure');

        $result = $this->tools($files, texts: $texts)->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 9]);

        self::assertSame(ChatRunFileTools::NO_TEXT, $result->text);
    }

    public function testAFileWithoutTextPointsToTheVisionTool(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(6, 'photo.jpg', 'chat/photo.jpg', 'web_upload', ''));

        $result = $this->tools($files)->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 6]);

        self::assertSame(ChatRunFileTools::NO_TEXT, $result->text);
    }

    public function testAGeneratedReportWithoutExtractedTextIsReadFromDisk(): void
    {
        $dir = sys_get_temp_dir().'/chat-run-file-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/report.md', "# Report\n\nThe kitchen costs 12,404 euros.");
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(50, 'report.md', 'research/report.md', 'generated', ''));
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('absolutePath')->willReturn($dir.'/report.md');

        try {
            $result = (new ChatRunFileTools($files, $catalog, $this->createStub(AnalyzeImageTool::class)))
                ->run($this->scope(), $this->state(), ChatRunFileTools::READ_DOCUMENT, ['file_id' => 50]);
        } finally {
            unlink($dir.'/report.md');
            rmdir($dir);
        }

        self::assertStringContainsString('The kitchen costs 12,404 euros.', $result->text);
    }

    public function testAPictureIsLookedAtInPlaceAndComesBackAsText(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(4711, 'floorplan.png', 'chat/floorplan.png', 'web_upload', ''));
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::once())->method('analyseStored')->with('chat/floorplan.png', 'Where is the window?', self::USER, 'de')
            ->willReturn(['text' => 'The window is on the left wall.', 'isError' => false, 'summary' => 'image']);
        $state = $this->state();

        $result = $this->tools($files, $vision)->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 4711, 'prompt' => 'Where is the window?']);

        self::assertSame("Picture: floorplan.png\nfile_id: 4711\n\nThe window is on the left wall.", $result->text);
        self::assertSame([4711], $state->analyzed);
    }

    public function testTheVisionCallCountsAgainstTheRunsCost(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(fn (int $u, int $c, ?string $g, int $id): File => $this->file($id, $id.'.png', 'chat/'.$id.'.png', 'web_upload', ''));
        $vision = $this->createStub(AnalyzeImageTool::class);
        $vision->method('analyseStored')->willReturnOnConsecutiveCalls(
            ['text' => 'seen', 'isError' => false, 'summary' => 'image', 'chargedCost' => 0.0042],
            ['text' => 'Vision model returned an empty description.', 'isError' => true, 'summary' => 'error', 'chargedCost' => 0.001],
            ['text' => 'No vision model.', 'isError' => true, 'summary' => 'error'],
        );
        $tools = $this->tools($files, $vision);
        $state = $this->state();
        $state->costMicro = 10_000;

        $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 1]);
        $failed = $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 2]);
        $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 3]);

        self::assertTrue($failed->failed);
        self::assertSame(10_000 + 4_200 + 1_000, $state->costMicro, 'a billed call counts even when it failed; an unbilled one adds nothing');
    }

    public function testOnlyPicturesGoToTheVisionModel(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(5, 'report.pdf', 'chat/report.pdf', 'web_upload', 'text'));
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::never())->method('analyseStored');

        $result = $this->tools($files, $vision)->run($this->scope(), $this->state(), ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 5]);

        self::assertSame(ChatRunFileTools::NOT_A_PICTURE, $result->text);
    }

    public function testARunLooksAtAFewPicturesAtMost(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(fn (int $u, int $c, ?string $g, int $id): File => $this->file($id, $id.'.png', 'chat/'.$id.'.png', 'web_upload', ''));
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::exactly(ChatRunFileTools::MAX_PICTURES + 1))->method('analyseStored')
            ->willReturn(['text' => 'seen', 'isError' => false, 'summary' => 'image']);
        $tools = $this->tools($files, $vision);
        $state = $this->state();

        for ($id = 1; $id <= ChatRunFileTools::MAX_PICTURES; ++$id) {
            $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => $id]);
        }
        $again = $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 1, 'prompt' => 'the text only']);
        $more = $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 99]);

        self::assertFalse($again->failed, 'a picture already looked at may be looked at again');
        self::assertSame(ChatRunFileTools::PICTURES_USED, $more->text);
        self::assertCount(ChatRunFileTools::MAX_PICTURES, $state->analyzed);
    }

    public function testSeveralPicturesGoToTheVisionModelInOneCall(): void
    {
        $together = $this->createMock(ChatRunPicturesTogether::class);
        $together->expects(self::once())->method('look')
            ->with(self::anything(), [21 => 'chat/21.png', 22 => 'chat/22.png'], 'Which one is darker?')
            ->willReturn(['text' => 'Picture 2 is darker.', 'costMicro' => 3_000]);
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::never())->method('analyseStored');
        $state = $this->state();

        $result = $this->tools($this->pictures(), $vision, together: $together)
            ->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [21, '22', 21], 'prompt' => 'Which one is darker?']);

        self::assertFalse($result->failed);
        self::assertSame("The vision model looked at these pictures together:\n- Picture 1: 21.png · file_id 21\n- Picture 2: 22.png · file_id 22\n\nPicture 2 is darker.", $result->text);
        self::assertSame([21, 22], $state->analyzed);
        self::assertSame(3_000, $state->costMicro);
    }

    public function testAVisionModelThatTakesOnePictureLooksAtEachOnItsOwn(): void
    {
        $together = $this->createStub(ChatRunPicturesTogether::class);
        $together->method('look')->willReturn(null);
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::exactly(2))->method('analyseStored')->willReturnOnConsecutiveCalls(
            ['text' => "<think>\nIs it red?\n</think>\nA red tile.", 'isError' => false, 'summary' => 'image', 'chargedCost' => 0.001],
            ['text' => 'The file is broken.', 'isError' => true, 'summary' => 'error'],
        );
        $state = $this->state();

        $result = $this->tools($this->pictures(), $vision, together: $together)
            ->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [21, 22]]);

        self::assertFalse($result->failed, 'one picture that was looked at is an answer');
        self::assertStringStartsWith('The vision model looked at each picture on its own', $result->text);
        self::assertStringContainsString("Picture: 21.png\nfile_id: 21\n\nA red tile.", $result->text);
        self::assertStringContainsString("Picture: 22.png\nfile_id: 22\n\nNot looked at: The file is broken.", $result->text);
        self::assertSame(1_000, $state->costMicro);
    }

    public function testAnEmptyAnswerForSeveralPicturesIsBilledAndAskedAgainOneByOne(): void
    {
        $together = $this->createStub(ChatRunPicturesTogether::class);
        $together->method('look')->willReturn(['text' => '', 'costMicro' => 500]);
        $vision = $this->createStub(AnalyzeImageTool::class);
        $vision->method('analyseStored')->willReturn(['text' => 'seen', 'isError' => false, 'summary' => 'image']);
        $state = $this->state();

        $result = $this->tools($this->pictures(), $vision, together: $together)
            ->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [21, 22]]);

        self::assertStringStartsWith('The vision model looked at each picture on its own', $result->text);
        self::assertSame(500, $state->costMicro);
    }

    public function testOneFileOfAnotherChatAmongThePicturesSendsNothing(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(fn (int $u, int $c, ?string $g, int $id): ?File => 99 === $id ? null : $this->file($id, $id.'.png', 'chat/'.$id.'.png', 'web_upload', ''));
        $together = $this->createMock(ChatRunPicturesTogether::class);
        $together->expects(self::never())->method('look');
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::never())->method('analyseStored');
        $state = $this->state();

        $result = $this->tools($files, $vision, together: $together)->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [21, 99]]);

        self::assertSame(ChatRunFileTools::NOT_IN_CHAT, $result->text);
        self::assertSame([], $state->analyzed);
    }

    public function testADocumentAmongThePicturesSendsNothing(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(fn (int $u, int $c, ?string $g, int $id): File => $this->file($id, 'f', 22 === $id ? 'chat/22.pdf' : 'chat/21.png', 'web_upload', ''));
        $together = $this->createMock(ChatRunPicturesTogether::class);
        $together->expects(self::never())->method('look');

        $result = $this->tools($files, together: $together)->run($this->scope(), $this->state(), ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [21, 22]]);

        self::assertSame(ChatRunFileTools::NOT_A_PICTURE, $result->text);
    }

    public function testOneCallTakesThreePicturesAtMostAndARunTwelve(): void
    {
        $together = $this->createStub(ChatRunPicturesTogether::class);
        $together->method('look')->willReturn(['text' => 'seen', 'costMicro' => 0]);
        $tools = $this->tools($this->pictures(), together: $together);
        $state = $this->state();

        $four = $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [1, 2, 3, 4]]);
        foreach ([[1, 2, 3], [4, 5, 6], [7, 8, 9], [10, 11]] as $ids) {
            self::assertFalse($tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => $ids])->failed);
        }
        $over = $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [11, 12, 13]]);
        $again = $tools->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_ids' => [1, 11]]);

        self::assertSame(ChatRunFileTools::TOO_MANY, $four->text);
        self::assertSame(ChatRunFileTools::PICTURES_USED, $over->text);
        self::assertCount(11, $state->analyzed, 'a refused call uses up no picture');
        self::assertFalse($again->failed, 'pictures already looked at may be compared again');
    }

    public function testACallWithoutAUsableFileIdLooksAtNothing(): void
    {
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::never())->method('analyseStored');
        $tools = $this->tools($this->pictures(), $vision);

        foreach ([[], ['file_ids' => [21, 'x']], ['file_ids' => [0]], ['file_id' => '-3']] as $args) {
            self::assertSame(ChatRunFileTools::NOT_IN_CHAT, $tools->run($this->scope(), $this->state(), ChatRunFileTools::ANALYZE_IMAGE, $args)->text);
        }
    }

    public function testAPictureThatIsNoLongerStoredIsNotSent(): void
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturn($this->file(8, 'gone.png', 'chat/gone.png', 'web_upload', ''));
        $vision = $this->createMock(AnalyzeImageTool::class);
        $vision->expects(self::never())->method('analyseStored');
        $state = $this->state();

        $result = $this->tools($files, $vision, onDisk: false)->run($this->scope(), $state, ChatRunFileTools::ANALYZE_IMAGE, ['file_id' => 8]);

        self::assertSame(ChatRunFileTools::MISSING, $result->text);
        self::assertSame([], $state->analyzed);
    }

    public function testTheVisionToolIsOfferedOnlyWithAVisionModel(): void
    {
        $vision = $this->createStub(AnalyzeImageTool::class);
        $vision->method('isAvailable')->willReturn(true);
        $names = static fn (array $d): array => array_map(static fn (array $x): string => (string) $x['function']['name'], $d);

        self::assertSame(['list_files', 'read_document', 'analyze_image'], $names($this->tools($this->createStub(ChatFileRepository::class), $vision)->declarations($this->scope())));
        self::assertSame(['list_files', 'read_document'], $names($this->tools($this->createStub(ChatFileRepository::class))->declarations($this->scope())));
    }

    private function pictures(): ChatFileRepository
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(fn (int $u, int $c, ?string $g, int $id): File => $this->file($id, $id.'.png', 'chat/'.$id.'.png', 'web_upload', ''));

        return $files;
    }

    private function tools(ChatFileRepository $files, ?AnalyzeImageTool $vision = null, bool $onDisk = true, ?ChatRunPicturesTogether $together = null, ?InputFileText $texts = null): ChatRunFileTools
    {
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('normalizeRelativePath')->willReturnArgument(0);
        $catalog->method('absolutePath')->willReturn($onDisk ? '/var/uploads/x' : null);

        return new ChatRunFileTools($files, $catalog, $vision ?? $this->createStub(AnalyzeImageTool::class), $together, texts: $texts);
    }

    private function file(int $id, string $name, string $path, string $source, string $text, string $status = 'extracted'): File
    {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn($id);
        $file->method('getFileName')->willReturn($name);
        $file->method('getFilePath')->willReturn($path);
        $file->method('getSource')->willReturn($source);
        $file->method('getFileText')->willReturn($text);
        $file->method('getStatus')->willReturn($status);
        $file->method('getCreatedAt')->willReturn(1_795_000_000);

        return $file;
    }

    private function scope(?string $groupKey = null): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT);

        return new ChatRunScope($user, $chat, null === $groupKey ? null : new ProjectTurnContext($groupKey, 'Kitchen', null));
    }

    private function state(): ChatRunState
    {
        return new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER, self::CHAT, null, null, null, 'de', '', [], 1);
    }
}
