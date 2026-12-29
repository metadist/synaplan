<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

use App\Service\File\FileStorageService;
use Psr\Log\LoggerInterface;

/**
 * Reads a stored `.eml` or `.msg` through Tika: its metadata list and its
 * unpacked parts. The parts land in fresh temporary files under names this
 * class picks; a name from the mail is only ever a display name.
 */
final readonly class MailFileReader
{
    /** Zip entries read from one unpack answer, whatever the mail claims. */
    private const MAX_ZIP_ENTRIES = 500;

    public function __construct(
        private MailPartsSource $tika,
        private MailFilesConfig $config,
        private LoggerInterface $logger,
    ) {
    }

    public function read(string $absolutePath, string $extension, int $depth): ParsedMail
    {
        if (!$this->tika->isEnabled()) {
            return ParsedMail::failed(ParsedMail::NO_TIKA);
        }

        $contentType = 'msg' === strtolower($extension) ? 'application/vnd.ms-outlook' : 'message/rfc822';
        $tree = $this->tika->readParts($absolutePath, $contentType);
        if (null === $tree || [] === $tree) {
            return ParsedMail::failed(ParsedMail::UNREADABLE);
        }

        $zipPath = $this->tika->unpackToFile($absolutePath, $contentType);
        $zip = null;
        try {
            [$zip, $entries, $indexes] = $this->openZip($zipPath);
            $plan = MailPartPlanner::plan($tree, $entries, $depth, $this->config->maxDepth(), $this->config->maxAttachments());
            if (null !== $plan->failure) {
                return ParsedMail::failed($plan->failure);
            }

            $body = 'eml' === strtolower($extension) ? PlainMailBody::fromFile($absolutePath) : null;
            $attachments = [];
            $leftOut = $plan->leftOut;
            foreach ($plan->parts as $part) {
                $temp = $this->materialize($part, $zip, $indexes, $entries);
                if (null === $temp) {
                    $leftOut[] = new LeftOut($part->name, LeftOut::TOO_LARGE);
                    continue;
                }
                $attachments[] = new MailAttachment($part->name, $temp, $part->mime);
            }

            return new ParsedMail(null, $plan->headers, $body ?? $plan->body, $attachments, $leftOut);
        } finally {
            $zip?->close();
            if (\is_string($zipPath) && '' !== $zipPath) {
                @unlink($zipPath);
            }
        }
    }

    /**
     * Entries of Tika's zip by number. Nothing is extracted to a path that
     * comes from the zip.
     *
     * @return array{0: ?\ZipArchive, 1: list<array{name: string, size: int}>, 2: list<int>}
     */
    private function openZip(?string $zipPath): array
    {
        if (null === $zipPath || '' === $zipPath) {
            return [null, [], []];
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($zipPath, \ZipArchive::RDONLY)) {
            $this->logger->warning('Mail: Tika unpack answer is not a zip');

            return [null, [], []];
        }

        $entries = [];
        $indexes = [];
        $count = min($zip->numFiles, self::MAX_ZIP_ENTRIES);
        for ($i = 0; $i < $count; ++$i) {
            $stat = $zip->statIndex($i);
            if (false === $stat || str_ends_with($stat['name'], '/')) {
                continue;
            }
            $entries[] = ['name' => $stat['name'], 'size' => $stat['size']];
            $indexes[] = $i;
        }

        return [$zip, $entries, $indexes];
    }

    /**
     * Write one part to a new temporary file, at most the upload size limit.
     *
     * @param list<int>                            $indexes
     * @param list<array{name: string, size: int}> $entries
     */
    private function materialize(PlannedPart $part, ?\ZipArchive $zip, array $indexes, array $entries): ?string
    {
        $max = FileStorageService::getMaxFileSize();
        if (null !== $part->text) {
            return \strlen($part->text) > $max ? null : $this->tempWith(static fn ($out): int|false => fwrite($out, (string) $part->text));
        }
        if (null === $zip || null === $part->zipIndex || $entries[$part->zipIndex]['size'] > $max) {
            return null;
        }

        $in = $zip->getStreamIndex($indexes[$part->zipIndex]);
        if (false === $in) {
            return null;
        }
        $temp = $this->tempWith(static fn ($out): int|false => stream_copy_to_stream($in, $out, $max + 1));
        fclose($in);
        if (null !== $temp && (int) filesize($temp) > $max) {
            @unlink($temp);

            return null;
        }

        return $temp;
    }

    /**
     * @param callable(resource): (int|false) $write
     */
    private function tempWith(callable $write): ?string
    {
        $temp = tempnam(sys_get_temp_dir(), 'mailpart');
        if (false === $temp) {
            return null;
        }
        $out = fopen($temp, 'w');
        if (false === $out) {
            @unlink($temp);

            return null;
        }
        $written = $write($out);
        fclose($out);
        if (false === $written) {
            @unlink($temp);

            return null;
        }

        return $temp;
    }
}
