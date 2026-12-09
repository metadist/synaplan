<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\Chat\ChatDeletionService;
use App\Service\Project\File\ProjectFileIntake;
use App\Service\Project\File\ProjectResearchReport;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectSourceService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Gate G26 against the real database: what a project chat drops or makes
 * belongs to the project (`03` §20.2). Each line of the gate is one test.
 */
final class ProjectFileIntakeTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private ProjectFileIntake $intake;
    private ProjectFileRepository $rows;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->intake = $container->get(ProjectFileIntake::class);
        $this->rows = $container->get(ProjectFileRepository::class);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testGateG26AFileAttachedInOneChatIsFoundByASecondChatOfTheProject(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $file = $this->attachment($owner, 'offer.pdf');

        self::assertTrue($this->intake->attached($file, $chat, $this->message($chat, 'Here is the offer', $file)));

        $second = $this->newChat($owner, $project);
        $folder = static::getContainer()->get(ProjectChatScope::class)->forChat($second)?->groupKey;
        self::assertSame($project->getGroupKey(), $folder);
        self::assertSame($folder, $this->stored($file)->getGroupKey(), 'the second chat searches the folder the file is in');
    }

    public function testGateG26AnAttachmentIsListedUnderFilesWithOriginChat(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $file = $this->attachment($owner, 'offer.pdf');
        $this->intake->attached($file, $chat, $this->message($chat, 'Here is the offer', $file));

        self::assertSame(ProjectFile::ORIGIN_CHAT, $this->originInList($project, $file));
        self::assertNotNull($this->row($project, $file)?->getReadQueuedAt(), 'the background unit was asked to index and sort it');
    }

    public function testGateG26AMadeDocumentAndAMadePictureAreListedWithOriginMade(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $question = $this->message($chat, 'Write a handout and draw the logo');
        $document = $this->madeFile($owner, 'handout.docx', 'docx', 'document', '# Handout');
        $picture = $this->madeFile($owner, 'logo.png', 'image', 'image', '');

        self::assertTrue($this->intake->made($document, $question->getId()));
        self::assertTrue($this->intake->made($picture, $question->getId()));

        self::assertSame(ProjectFile::ORIGIN_MADE, $this->originInList($project, $document));
        self::assertSame(ProjectFile::ORIGIN_MADE, $this->originInList($project, $picture));
    }

    public function testGateG26AResearchReportOfAProjectChatIsListedAsAMadeMarkdownFile(): void
    {
        [, $project, $chat] = $this->projectChat();
        $reply = $this->message($chat, "# Heat pumps in old houses\n\nThey work with large radiators.", null, 'OUT');

        $file = static::getContainer()->get(ProjectResearchReport::class)->keep($reply, $chat, 'en');

        self::assertInstanceOf(File::class, $file);
        self::assertSame('md', $file->getFileType());
        self::assertStringContainsString('They work with large radiators.', $file->getFileText());
        self::assertSame(ProjectFile::ORIGIN_MADE, $this->originInList($project, $file));
    }

    public function testAResearchReportOutsideAProjectStoresNoFile(): void
    {
        $owner = $this->newUser('intake-plain');
        $chat = $this->newChat($owner);
        $reply = $this->message($chat, "# Heat pumps\n\nText.", null, 'OUT');
        $before = $this->fileCount($owner);

        self::assertNull(static::getContainer()->get(ProjectResearchReport::class)->keep($reply, $chat, 'en'));
        self::assertSame($before, $this->fileCount($owner));
    }

    public function testGateG26DeletingTheChatKeepsItsFilesInTheProject(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $file = $this->attachment($owner, 'offer.pdf');
        $question = $this->message($chat, 'Here is the offer', $file);
        $this->intake->attached($file, $chat, $question);
        $made = $this->madeFile($owner, 'handout.docx', 'docx', 'document', '# Handout');
        $made->setMessageId($question->getId());
        $this->intake->made($made, $question->getId());
        $this->em->flush();

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $owner->getId(), $chat);
        $this->em->clear();

        foreach ([$file, $made] as $kept) {
            $stored = $this->em->find(File::class, $kept->getId());
            self::assertInstanceOf(File::class, $stored);
            self::assertSame($project->getGroupKey(), $stored->getGroupKey());
            self::assertNotNull($this->rows->findInProject((int) $project->getId(), (int) $kept->getId()));
        }
    }

    public function testGateG26MovingTheChatOutKeepsTheFilesAndTheChatNoLongerSearchesTheProject(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $file = $this->attachment($owner, 'offer.pdf');
        $question = $this->message($chat, 'Here is the offer', $file);
        $this->intake->attached($file, $chat, $question);

        static::getContainer()->get(ProjectChatMembership::class)->move($chat, null);

        self::assertSame($project->getGroupKey(), $this->stored($file)->getGroupKey());
        self::assertNotNull($this->row($project, $file));
        self::assertNull(static::getContainer()->get(ProjectChatScope::class)->forChat($chat));
        self::assertTrue($question->getFiles()->contains($file), 'the chat still shows its own attachment');

        $later = $this->attachment($owner, 'later.pdf');
        self::assertFalse($this->intake->attached($later, $chat, $this->message($chat, 'One more', $later)));
        self::assertNull($this->stored($later)->getGroupKey());
    }

    public function testGateG26AFullProjectDoesNotStopTheChatAndTheChatSaysSoOnce(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ProjectsConfig::GROUP, ProjectsConfig::MAX_SOURCES, '1');
        [$owner, $project, $chat] = $this->projectChat();
        $this->newProjectFile($project, 'already-there.txt');

        $first = $this->attachment($owner, 'first.pdf');
        $firstMessage = $this->message($chat, 'First', $first);
        $second = $this->attachment($owner, 'second.pdf');
        $secondMessage = $this->message($chat, 'Second', $second);

        self::assertFalse($this->intake->attached($first, $chat, $firstMessage));
        self::assertFalse($this->intake->attached($second, $chat, $secondMessage));

        self::assertNull($this->stored($first)->getGroupKey(), 'the file stays a chat attachment');
        self::assertNull($this->row($project, $first));
        self::assertTrue($firstMessage->getFiles()->contains($first));
        self::assertSame('1', $firstMessage->getMeta(MessageMeta::KEY_PROJECT_FULL));
        self::assertNull($secondMessage->getMeta(MessageMeta::KEY_PROJECT_FULL), 'the chat says so once');
    }

    public function testGateG26AShortLivedFileNeverJoins(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $question = $this->message($chat, 'Incognito');
        $attached = $this->attachment($owner, 'secret.pdf')->setEphemeral(true);
        $made = $this->madeFile($owner, 'secret.docx', 'docx', 'document', 'Secret')->setEphemeral(true);
        $this->em->flush();

        self::assertFalse($this->intake->attached($attached, $chat, $question));
        self::assertFalse($this->intake->made($made, $question->getId()));
        self::assertNull($this->stored($attached)->getGroupKey());
        self::assertNull($this->row($project, $made));
    }

    public function testGateG26TheProjectComesFromTheChatsRowNotFromWhatTheCallerNames(): void
    {
        [$owner, $project] = $this->projectChat();
        $plain = $this->newChat($owner);
        $question = $this->message($plain, 'project_id='.$project->getId().' group_key='.$project->getGroupKey());
        $question->setMeta(MessageMeta::KEY_PROJECT, (string) $project->getId());
        $this->em->flush();
        $file = $this->attachment($owner, 'offer.pdf');
        $made = $this->madeFile($owner, 'handout.docx', 'docx', 'document', '# Handout');

        self::assertFalse($this->intake->attached($file, $plain, $question));
        self::assertFalse($this->intake->made($made, $question->getId()));
        self::assertNull($this->stored($file)->getGroupKey());
        self::assertSame([], $this->rows->byFileInProject((int) $project->getId()));
    }

    public function testGateG26AChatOfAnotherAccountCannotAddToMyProject(): void
    {
        [$owner, $project, $ownChat] = $this->projectChat();
        $stranger = $this->newUser('intake-stranger');
        $forged = $this->newChat($stranger, $project);
        $theirs = $this->attachment($stranger, 'theirs.pdf');
        $theirMessage = $this->message($forged, 'Mine now?', $theirs);

        self::assertFalse($this->intake->attached($theirs, $forged, $theirMessage), 'a chat row that names my project is not in it');
        self::assertFalse($this->intake->made($this->madeFile($stranger, 'theirs.docx', 'docx', 'document', 'x'), $theirMessage->getId()));
        self::assertFalse($this->intake->attached($theirs, $ownChat, $this->message($ownChat, 'Take theirs')), 'my chat does not take a file of another account');
        self::assertFalse($this->intake->made($this->madeFile($owner, 'mine.docx', 'docx', 'document', 'x'), $theirMessage->getId()), 'a made file follows a message of its own account only');

        self::assertNull($this->stored($theirs)->getGroupKey());
        self::assertSame([], $this->rows->byFileInProject((int) $project->getId()));
    }

    public function testAFileAPersonFiledInALibraryFolderIsNotTakenOutOfIt(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $file = $this->attachment($owner, 'filed.pdf')->setGroupKey('Taxes');
        $this->em->flush();

        self::assertFalse($this->intake->attached($file, $chat, $this->message($chat, 'See this', $file)));
        self::assertSame('Taxes', $this->stored($file)->getGroupKey());
        self::assertNull($this->row($project, $file));
    }

    public function testAnUnfiledLibraryFileAttachedInAProjectChatJoins(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $file = $this->attachment($owner, 'library.pdf')->setSource('web_upload')->setGroupKey('DEFAULT');
        $this->em->flush();

        self::assertTrue($this->intake->attached($file, $chat, $this->message($chat, 'See this', $file)));

        self::assertSame($project->getGroupKey(), $this->stored($file)->getGroupKey());
        self::assertSame(ProjectFile::ORIGIN_CHAT, $this->row($project, $file)?->getOrigin());
    }

    public function testAReportDeliveredTwiceIsStoredOnce(): void
    {
        [$owner, , $chat] = $this->projectChat();
        $reply = $this->message($chat, "# Heat pumps\n\nText.", null, 'OUT');
        $reports = static::getContainer()->get(ProjectResearchReport::class);

        $first = $reports->keep($reply, $chat, 'en');
        $count = $this->fileCount($owner);
        $second = $reports->keep($reply, $chat, 'en');

        self::assertInstanceOf(File::class, $first);
        self::assertSame($first->getId(), $second?->getId());
        self::assertSame($count, $this->fileCount($owner));
    }

    public function testAFileInTheFolderWithoutItsRowGetsTheRow(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $question = $this->message($chat, 'Write a handout');
        $made = $this->madeFile($owner, 'handout.docx', 'docx', 'document', '# Handout');
        $made->setGroupKey($project->getGroupKey());
        $this->em->flush();
        self::assertNull($this->row($project, $made));

        self::assertTrue($this->intake->made($made, $question->getId()));

        self::assertSame(ProjectFile::ORIGIN_MADE, $this->row($project, $made)?->getOrigin());
    }

    public function testAnEditedDocumentOfTheProjectIsIndexedAgain(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $question = $this->message($chat, 'Write a handout');
        $made = $this->madeFile($owner, 'handout.docx', 'docx', 'document', '# Handout');
        self::assertTrue($this->intake->made($made, $question->getId()));
        $made->markVectorized();
        $this->row($project, $made)?->setReadQueuedAt(null);
        $this->em->flush();

        $made->setFileText('# Handout, second version');
        self::assertTrue($this->intake->edited($made, $question->getId()));

        self::assertSame(File::VECTOR_STATE_NONE, $this->stored($made)->getVectorState());
        self::assertNotNull($this->row($project, $made)?->getReadQueuedAt(), 'handed to the background unit again');
    }

    public function testTakingTheSameFileTwiceKeepsOneRow(): void
    {
        [$owner, $project, $chat] = $this->projectChat();
        $question = $this->message($chat, 'Write a handout');
        $made = $this->madeFile($owner, 'handout.docx', 'docx', 'document', '# Handout');

        self::assertTrue($this->intake->made($made, $question->getId()));
        self::assertTrue($this->intake->made($made, $question->getId()));

        self::assertCount(1, $this->rows->byFileInProject((int) $project->getId()));
    }

    /**
     * @return array{0: User, 1: Project, 2: Chat}
     */
    private function projectChat(): array
    {
        $owner = $this->newUser('intake');
        $project = $this->newProject($owner);

        return [$owner, $project, $this->newChat($owner, $project)];
    }

    private function attachment(User $owner, string $name): File
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFilePath('')
            ->setFileType('pdf')
            ->setFileName($name)
            ->setFileSize(10)
            ->setFileMime('application/pdf')
            ->setFileText('Offer for the kitchen, 12,400 EUR.')
            ->setSource('chat_attachment')
            ->setStatus('extracted');
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    private function madeFile(User $owner, string $name, string $type, string $kind, string $text): File
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFilePath('')
            ->setFileType($type)
            ->setFileName($name)
            ->setFileSize(10)
            ->setFileMime('application/octet-stream')
            ->setFileText($text)
            ->setSource('generated')
            ->setOriginKind($kind)
            ->setStatus('generated');
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    private function message(Chat $chat, string $text, ?File $file = null, string $direction = 'IN'): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setText($text)
            ->setDirection($direction)
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setTopic('CHAT')
            ->setDateTime(date('YmdHis'))
            ->setUnixTimestamp(time());
        if ($file instanceof File) {
            $message->addFile($file);
        }
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function stored(File $file): File
    {
        $this->em->refresh($file);

        return $file;
    }

    private function row(Project $project, File $file): ?ProjectFile
    {
        return $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
    }

    private function originInList(Project $project, File $file): ?string
    {
        foreach (static::getContainer()->get(ProjectSourceService::class)->list($project) as $source) {
            $listed = $source->toArray();
            if ($listed['id'] === $file->getId()) {
                return $listed['origin'];
            }
        }

        return null;
    }

    private function fileCount(User $owner): int
    {
        return static::getContainer()->get(FileRepository::class)->count(['userId' => $owner->getId()]);
    }
}
