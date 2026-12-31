<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\WebFetchTool;
use App\Entity\Message;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Research\UrlContentService;
use Psr\Log\LoggerInterface;

/**
 * A run in a project chat answers from the project's files before the web
 * ({@see ProjectFilesFirst}), as a planned turn does: it searches the web
 * only when the person asked for the web for this message, and without that
 * it opens only a page whose address the person wrote in the message.
 *
 * A search phrase or an address the model writes can hold what the run read
 * in the files. So the rule is applied at the call, in code. What a prompt
 * asks of the model does not hold it.
 *
 * Whether the person asked stands on the answer's message, written before
 * the run starts ({@see WEB_ASKED}). The addresses are read from the
 * person's message at every call. Whatever cannot be read counts as not
 * asked and not named.
 */
final readonly class ChatRunFilesFirst
{
    /** Meta of the answer's message: "1" when the person asked for the web for the message the run answers. */
    public const WEB_ASKED = 'web_asked';

    public function __construct(
        private MessageRepository $messages,
        private MessageMetaRepository $meta,
        private UrlContentService $pages,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What stands in for a web call the run may not make, or null when it may run.
     *
     * @param string               $tool the web tool of the registry that is called: reading a page, or a search
     * @param array<string, mixed> $args
     */
    public function heldBack(ChatRunScope $scope, ChatRunState $state, string $tool, array $args): ?ChatToolResult
    {
        if (null === $scope->project || $this->asked($state)) {
            return null;
        }
        if (WebFetchTool::NAME !== $tool) {
            $this->logger->info('ChatRunFilesFirst: held back, a project chat searches the web only when the person asked', ['run' => $state->runId]);

            return ChatToolResult::failed(ProjectFilesFirst::NO_SEARCH);
        }
        if ($this->named($state, $args['url'] ?? null)) {
            return null;
        }
        // The address stays out of the log: it can hold what the run read.
        $this->logger->info('ChatRunFilesFirst: held back, a project chat opens only pages the person named', ['run' => $state->runId]);

        return ChatToolResult::failed(ProjectFilesFirst::NO_PAGE);
    }

    private function asked(ChatRunState $state): bool
    {
        return null !== $state->replyMessageId
            && '1' === $this->meta->findByMessageAndKey($state->replyMessageId, self::WEB_ASKED)?->getMetaValue();
    }

    /**
     * Whether the person wrote this address in the message, character for
     * character: the case of a letter, a fragment or a parameter more is
     * another address. One slash at the end does not count, because a model
     * adds it to a bare host. More than one would be a way to count.
     */
    private function named(ChatRunState $state, mixed $url): bool
    {
        if (!\is_string($url) || '' === trim($url) || null === $state->incomingMessageId) {
            return false;
        }
        $message = $this->messages->find($state->incomingMessageId);
        if (!$message instanceof Message || $message->getChatId() !== $state->chatId || 'IN' !== $message->getDirection()) {
            return false;
        }
        $wanted = self::withoutEndSlash(trim($url));
        foreach ($this->pages->extractUrls($message->getText()) as $written) {
            if (self::withoutEndSlash($written) === $wanted) {
                return true;
            }
        }

        return false;
    }

    private static function withoutEndSlash(string $url): string
    {
        return str_ends_with($url, '/') ? substr($url, 0, -1) : $url;
    }
}
