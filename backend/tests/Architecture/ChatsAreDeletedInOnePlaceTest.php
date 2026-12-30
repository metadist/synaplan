<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only ChatEraser deletes the row of a chat. Every other way would leave
 * behind what belongs to the chat: its messages would lose their chat and stay
 * for good, where nobody can see or delete them.
 */
final class ChatsAreDeletedInOnePlaceTest extends TestCase
{
    private const ERASER = 'src/Service/Chat/Erasure/ChatEraser.php';
    private const REPOSITORY = 'src/Repository/ChatRepository.php';

    /** A chat is removed as an object, by a query, or with the delete of the connection. */
    private const DELETES_CHATS = '/->remove\(\s*\$(?:\w+->)*\w*chat\w*\s*[,)]'
        .'|\b(?:DELETE\s+(?:\w+\s+)?FROM|TRUNCATE(?:\s+TABLE)?)\s+`?BCHATS\b'
        .'|\bDELETE\s+(?:FROM\s+)?(?:App\\\\+Entity\\\\+Chat|\'\s*\.\s*Chat::class)\b'
        .'|->delete\(\s*(?:Chat::class|[\'"]`?BCHATS\b)/i';

    /** The one query for it, by the name of the repository it is called on. */
    private const CALLS_THE_QUERY = '/\bchats?(?:Repository|Repo)?->deleteByIds\(/i';

    public function testOnlyTheEraserDeletesAChat(): void
    {
        $deleting = $calling = [];
        foreach ($this->sources() as $file => $source) {
            if (1 === preg_match(self::DELETES_CHATS, $source)) {
                $deleting[] = $file;
            }
            if (1 === preg_match(self::CALLS_THE_QUERY, $source)) {
                $calling[] = $file;
            }
        }

        $advice = 'Delete a chat with ChatDeletionService, or with ChatEraser inside a transaction of your own. They take along what belongs to it.';
        self::assertSame([self::REPOSITORY], $deleting, $advice);
        self::assertSame([self::ERASER], $calling, $advice);
        self::assertSame(1, preg_match_all('/->delete\(|\bDELETE\s+FROM\b/', $this->sources()[self::REPOSITORY]), 'The repository of the chats has one query that deletes.');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function code(): iterable
    {
        yield 'the entity manager' => ['$this->em->remove($chat);', true];
        yield 'the entity manager, a chat of something' => ['$em->remove($session->chat);', true];
        yield 'another name' => ['$em->remove($widgetChat);', true];
        yield 'SQL' => ['"DELETE FROM BCHATS WHERE BID = ?"', true];
        yield 'SQL with an alias' => ['"DELETE c FROM BCHATS c JOIN BUSER u"', true];
        yield 'the connection' => ["\$db->delete('BCHATS', ['BID' => 1])", true];
        yield 'the query builder' => ["\$qb->delete(Chat::class, 'c')", true];
        yield 'DQL' => ["'DELETE FROM App\\Entity\\Chat c'", true];
        yield 'DQL with the class' => ["'DELETE FROM '.Chat::class.' c'", true];
        yield 'the summaries of chats' => ['"DELETE FROM BCHATSUMMARIES WHERE BCHATID = ?"', false];
        yield 'a message' => ['$this->em->remove($message);', false];
    }

    #[DataProvider('code')]
    public function testTheSearchKnowsTheWaysToDelete(string $code, bool $deletes): void
    {
        self::assertSame($deletes, 1 === preg_match(self::DELETES_CHATS, $code));
    }

    /**
     * @return array<string, string> the code of the application and of the plugins, by file
     */
    private function sources(): array
    {
        $sources = [];
        $backend = \dirname(__DIR__, 2);
        foreach ([$backend.'/src', $backend.'/../plugins', '/plugins'] as $root) {
            if (!is_dir($root)) {
                continue;
            }
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ('php' === $file->getExtension()) {
                    $sources[str_replace($backend.'/', '', $file->getPathname())] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        ksort($sources);

        return $sources;
    }
}
