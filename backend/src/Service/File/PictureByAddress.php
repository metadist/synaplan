<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Research\UrlContentService;
use App\Service\Security\GuardedHttpFetch;
use App\Service\Security\SsrfGuard;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Loads a picture for a document from a web address.
 *
 * A model writes the document and every address in it, and such an address can
 * hold what the model read in a file or a mail. So only an address the person
 * wrote in this chat is requested, as they wrote it. Every other picture stays
 * a link in the document, which the reader opens or not.
 */
final readonly class PictureByAddress
{
    private const MAX_PICTURES = 8;
    private const MAX_BYTES = 10 * 1024 * 1024;
    /** A 24 megapixel photo passes. */
    private const MAX_PIXELS = 25_000_000;
    private const MAX_REDIRECTS = 3;
    /** For all pictures of one document together: the person waits for the file. */
    private const SECONDS = 20.0;
    /** The newest messages of the person that are read for addresses. */
    private const MESSAGES = 40;
    private const FORMATS = [ImageSignature::JPEG, ImageSignature::PNG, ImageSignature::GIF, ImageSignature::WEBP];

    private GuardedHttpFetch $fetch;

    public function __construct(
        private MessageRepository $messages,
        private UrlContentService $pages,
        private HttpClientInterface $http,
        SsrfGuard $ssrfGuard,
        private LoggerInterface $logger,
    ) {
        $this->fetch = new GuardedHttpFetch($http, $ssrfGuard);
    }

    /** The pictures the document of this turn may load. */
    public function forTurnOf(Message $message): AddressedPictures
    {
        $written = null;
        $requested = 0;
        $deadline = null;

        return new AddressedPictures(function (string $address) use ($message, &$written, &$requested, &$deadline): ?string {
            $meant = $this->pages->extractUrls($address);
            if (1 !== \count($meant)) {
                return null;
            }
            $written ??= $this->writtenByPerson($message);
            if (!\in_array($meant[0], $written, true) || ++$requested > self::MAX_PICTURES) {
                return null;
            }
            $deadline ??= microtime(true) + self::SECONDS;

            return $this->load($meant[0], $deadline - microtime(true));
        });
    }

    /**
     * Read from the stored messages. A step of a planned turn works on a copy
     * of the message whose text the planner wrote.
     *
     * @return list<string>
     */
    private function writtenByPerson(Message $message): array
    {
        $id = $message->getId();
        $stored = null === $id ? null : $this->messages->find($id);
        $person = Message::personOf($message);
        if (!$stored instanceof Message || Message::personOf($stored) !== $person) {
            return [];
        }
        $chatId = (int) $stored->getChatId();
        $texts = $chatId > 0 ? $this->messages->findLatestTextsOf($person, $chatId, self::MESSAGES) : [$stored->getText()];

        return array_values(array_unique(array_merge(...array_map($this->pages->extractUrls(...), $texts))));
    }

    private function load(string $url, float $seconds): ?string
    {
        if ($seconds <= 0) {
            return null;
        }
        try {
            $response = $this->fetch->request('GET', $url, [
                'headers' => ['Accept' => 'image/png, image/jpeg, image/gif, image/webp', 'User-Agent' => 'Synaplan/1.0 (+https://www.synaplan.com)'],
                'timeout' => $seconds,
                'max_duration' => $seconds,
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
        } catch (\Throwable $e) {
            $this->logger->info('PictureByAddress: a picture for a document could not be loaded', [
                'url' => FileHelper::redactUrlForLogging($url),
                'error' => $e::class,
            ]);

            return null;
        }

        return self::isPicture($bytes) ? $bytes : null;
    }

    private static function isPicture(string $bytes): bool
    {
        if (!\in_array(ImageSignature::of($bytes), self::FORMATS, true)) {
            return false;
        }
        $size = @getimagesizefromstring($bytes);

        return false !== $size && $size[0] > 0 && $size[1] > 0 && $size[0] * $size[1] <= self::MAX_PIXELS;
    }
}
