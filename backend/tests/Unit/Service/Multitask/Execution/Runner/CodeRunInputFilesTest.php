<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\FileRepository;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Runner\CodeRunInputFiles;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

final class CodeRunInputFilesTest extends TestCase
{
    public function testIdsThePlanNamedWin(): void
    {
        $node = new TaskNode('n2', Capability::CodeRun, ['n1'], [], ['inputFileIds' => [5, '6']]);

        self::assertSame([5, 6], $this->ids($node, $this->folderRead([11, 12])));
    }

    /** The plan may repeat a number somebody else wrote in the chat; the file behind it is the asker's own. */
    public function testWhereSeveralPeopleWriteANumberInThePlanMountsNothing(): void
    {
        $node = new TaskNode('n2', Capability::CodeRun, [], [], ['inputFileIds' => [5, '6']]);

        self::assertSame([5, 6], $this->ids($node, $this->context(attachments: [21])));
        self::assertSame([21], $this->ids($node, $this->context(attachments: [21], options: [SharedChats::TURN_OPTION => true])));
    }

    /** The files of everybody are listed for the account the chat lies in, not for the person who asks. */
    public function testTheFilesOfTheChatAreAskedForItsAccount(): void
    {
        $asked = [];
        $files = $this->createStub(FileRepository::class);
        $files->method('findFilesByChatId')->willReturnCallback(static function (int $userId, int $chatId) use (&$asked): array {
            $asked[] = [$userId, $chatId];

            return [];
        });
        $message = (new Message())->setUserId(7)->setAuthorId(8)->setChatId(11);

        foreach ([[], [SharedChats::TURN_OPTION => true]] as $options) {
            (new CodeRunInputFiles($files))->ofChat(new NodeContext($message, [], 8, ['language' => 'en'], $options), 8);
        }

        self::assertSame([[8, 11], [7, 11]], $asked);
    }

    public function testAPlanThatWiredOnlyTheFirstFileStillMountsTheWholeRead(): void
    {
        $node = new TaskNode('n2', Capability::CodeRun, ['n1']);

        $ids = $this->ids($node, $this->folderRead([11, 12]), ['file' => ['local_path' => '02/f11.csv', 'file_id' => 11]]);

        self::assertSame([21, 11, 12], $ids);
    }

    public function testTheFilesAFolderReadProducedAreMountedNextToTheUploads(): void
    {
        $node = new TaskNode('n2', Capability::CodeRun, ['n1']);

        self::assertSame([21, 11, 12], $this->ids($node, $this->folderRead([11, 12])));
    }

    public function testFilesOfOtherStepsAreNotMountedUnlessWired(): void
    {
        $context = $this->context(attachments: [21]);
        $context->setResult('n1', NodeResult::ok('Done.', [['local_path' => '02/out.csv', 'file_id' => 31]]));
        $node = new TaskNode('n2', Capability::CodeRun, ['n1']);

        self::assertSame([21], (new CodeRunInputFiles($this->createStub(FileRepository::class)))->ids($node, $context, [], 1));
    }

    /**
     * @param array<string, mixed> $inputs
     *
     * @return list<int>
     */
    private function ids(TaskNode $node, NodeContext $context, array $inputs = []): array
    {
        return (new CodeRunInputFiles($this->createStub(FileRepository::class)))->ids($node, $context, $inputs, 1);
    }

    /**
     * @param list<int> $fileIds
     */
    private function folderRead(array $fileIds): NodeContext
    {
        $context = $this->context(attachments: [21]);
        $context->setResult('n1', NodeResult::ok('Read files.', array_map(
            static fn (int $id): array => ['local_path' => '02/f'.$id.'.csv', 'name' => 'f'.$id.'.csv', 'file_id' => $id],
            $fileIds,
        ), ['folder_fetch' => true]));

        return $context;
    }

    /**
     * @param list<int>            $attachments
     * @param array<string, mixed> $options
     */
    private function context(array $attachments, array $options = []): NodeContext
    {
        $files = new ArrayCollection();
        foreach ($attachments as $id) {
            $file = new File();
            (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);
            $files->add($file);
        }
        $message = $this->createStub(Message::class);
        $message->method('getFiles')->willReturn($files);

        return new NodeContext($message, [], 1, ['language' => 'en'], $options);
    }
}
