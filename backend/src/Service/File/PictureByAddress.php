<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Repository\TypedTextRepository;
use App\Service\Research\UrlContentService;
use App\Service\Security\GuardedHttpFetch;
use App\Service\Security\SsrfGuard;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Loads a picture for a document from a web address.
 *
 * A model writes the document and every address in it, and such an address can
 * hold what the model read in a file or a mail. So only an address the person
 * typed in this chat is requested, spelled as they typed it. Every other
 * picture stays a link in the document, which the reader opens or not.
 */
final readonly class PictureByAddress
{
    /**
     * Pictures of one document, and addresses of one message: a message with
     * more of them is a text somebody pasted, and which of its addresses a
     * document asks for could spell out something.
     */
    private const MAX_PICTURES = 8;
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;
    /** For all pictures of one document together: the person waits for the file. */
    private const SECONDS = 20.0;
    /** The newest messages of the person that are read for addresses. */
    private const MESSAGES = 40;

    private GuardedHttpFetch $fetch;

    public function __construct(
        private MessageRepository $messages,
        private TypedTextRepository $typed,
        private UrlContentService $pages,
        private HttpClientInterface $http,
        SsrfGuard $ssrfGuard,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
        $this->fetch = new GuardedHttpFetch($http, $ssrfGuard);
    }

    /**
     * The pictures the document of this turn may load.
     *
     * @param list<string> $typedBesides what the person typed for this turn that no message of the chat holds
     */
    public function forTurnOf(Message $message, array $typedBesides = []): AddressedPictures
    {
        $typed = null;
        $deadline = null;
        $loaded = [];

        return new AddressedPictures(function (string $address) use ($message, $typedBesides, &$typed, &$deadline, &$loaded): ?string {
            $meant = $this->pages->extractUrls($address);
            $typed ??= $this->addressesIn([...$typedBesides, ...$this->typedBy($message)]);
            $key = 1 === \count($meant) ? self::key($meant[0]) : '';
            if (!isset($typed[$key])) {
                return null;
            }
            // Once each, however often and in however many spellings the document names it.
            if (!\array_key_exists($key, $loaded)) {
                $deadline ??= $this->now() + self::SECONDS;
                $loaded[$key] = \count($loaded) < self::MAX_PICTURES ? $this->load($typed[$key], $deadline) : null;
            }

            return $loaded[$key];
        });
    }

    /**
     * What the person of this turn typed in its chat. Which chat is
     * read from the stored message: a step of a planned turn works on a copy
     * of it that knows no chat and holds a text the planner wrote.
     *
     * @return list<string>
     */
    private function typedBy(Message $message): array
    {
        $id = $message->getId();
        $stored = null === $id ? null : $this->messages->find($id);
        $person = Message::personOf($message);
        if (!$stored instanceof Message || Message::personOf($stored) !== $person || (int) $stored->getChatId() <= 0) {
            return [];
        }

        return $this->typed->latest($person, (int) $stored->getChatId(), self::MESSAGES);
    }

    /**
     * @param list<string> $texts
     *
     * @return array<string, string> the address as it was typed, by its {@see key()}
     */
    private function addressesIn(array $texts): array
    {
        $typed = [];
        foreach ($texts as $text) {
            $addresses = $this->pages->extractUrls($text);
            foreach (\count($addresses) > self::MAX_PICTURES ? [] : $addresses as $address) {
                $typed[self::key($address)] ??= $address;
            }
        }

        return $typed;
    }

    /** A model spells an address its own way: the host in small letters, "%C3%A4" for "ä". */
    private static function key(string $address): string
    {
        $parts = explode('/', $address, 4);

        return strtolower($parts[0].'//'.($parts[2] ?? '')).'/'.rawurldecode($parts[3] ?? '');
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    private function load(string $url, float $deadline): ?string
    {
        // Each redirect is a request of its own, so the limit of one request is not the limit of all.
        $inTime = function () use ($deadline): void {
            if ($this->now() > $deadline) {
                throw new TransportException('The time for the pictures of this document is used up');
            }
        };
        try {
            $inTime();
            $response = $this->fetch->request('GET', $url, [
                'headers' => ['Accept' => 'image/png, image/jpeg, image/gif, image/webp', 'User-Agent' => 'Synaplan/1.0 (+https://www.synaplan.com)'],
                'timeout' => self::SECONDS,
                'on_progress' => $inTime,
            ], self::MAX_REDIRECTS);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $bytes = '';
            foreach ($this->http->stream($response) as $chunk) {
                $bytes .= $chunk->getContent();
                if (\strlen($bytes) > self::MAX_BYTES) {
                    $response->cancel();

                    return null;
                }
            }

            return $bytes;
        } catch (\Throwable $e) {
            $this->logger->info('PictureByAddress: a picture for a document could not be loaded', [
                'url' => FileHelper::redactUrlForLogging($url),
                'error' => $e::class,
            ]);

            return null;
        }
    }
}
