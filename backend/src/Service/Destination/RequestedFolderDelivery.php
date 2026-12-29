<?php

declare(strict_types=1);

namespace App\Service\Destination;

use App\Entity\Connection;
use App\Repository\ConnectionRepository;
use App\Service\Connection\PlannerChannel;
use App\Service\Connection\PlannerChannelCatalog;
use Psr\Log\LoggerInterface;

/**
 * Puts generated files into a user's connected folder — WebDAV/Nextcloud or
 * Dropbox, whichever the resolved connection is.
 *
 * Used by the `save_to_folder` multitask runner and as a chat fallback when
 * the user asked to file the result but the planner did not emit that node.
 */
final readonly class RequestedFolderDelivery
{
    /**
     * Connection types that count as a folder target. The type doubles as the
     * {@see DestinationProvider} id, so adding a type here requires a provider
     * with the same id.
     */
    private const FOLDER_TYPES = ['webdav', Connection::TYPE_DROPBOX];

    /** Also clouds that take no files here: naming one must not send the file to another. */
    private const CLOUD_NAMES = '(?<cloud>(?:next\s?cloud|owncloud|opencloud|dropbox|webdav|one\s?drive|google\s?drive|icloud|sharepoint)(?:-\d{1,2}(?!\d))?)';

    private const WEBDAV_CLOUDS = ['nextcloud', 'owncloud', 'opencloud', 'webdav'];

    /** Where a save goes, after "in", "to", "auf": a cloud or a folder. */
    private const SAVE_PLACE = '(?<!\bnot\s|\bnicht\s)\b(?:to|into|onto|in|on|under|im|ins|auf|nach|bei|unter|en|dentro\s+de|a\s+(?:mi|la|tu|su)|dans|sur|vers)\s+(?:\S+\s+){0,3}?'
        .'\S*?(?:next\s?cloud|owncloud|opencloud|dropbox|webdav|one\s?drive|google\s?drive|icloud|sharepoint|folder|ordner|carpeta|dossier)';

    /** "Save" as people write it: "speichere es", "leg es ab" (not the English "leg"), "guárdalo". */
    private const SAVE_VERBS = 'save|put|store|upload|leg(?:e|en|t|(?=\s+(?:es|sie|ihn|das|die|den|dies)\b))|ableg\\w*|speicher(?:e|n|t)?|gu[aá]rd[aeo]\\w*|enregistr\\w*|sauvegard\\w*';

    /**
     * "File it / the image in my Nextcloud": the verb. After an article or a
     * possessive it is the noun of "summarize the file in my Nextcloud".
     */
    private const FILE_VERB = '(?<!\bthe\s|\ba\s|\ban\s|\bthis\s|\bthat\s|\bmy\s|\byour\s|\bour\s|\bits\s|\btheir\s|\beach\s|\bevery\s|\bwhich\s)'
        .'file(?=\s+(?:it|them|this|that|these|those|the|a|an)\b)';

    /** "Kaydet", not "kaydetme" (do not save). */
    private const TR_SAVE = 'kayde[dt](?!me(?:\b|yin|yiniz))\w*';

    /**
     * All files of one call share this much time. It is meant for a chat turn:
     * its request may run for 300 seconds, and silent for that long it counts
     * as dead. Other callers pass their own limit.
     */
    private const SECONDS_FOR_ALL_FILES = 240;

    /** Kept free before PHP's own time limit, which would end the process without an answer. */
    private const SECONDS_BEFORE_PHP_LIMIT = 15;

    public function __construct(
        private ConnectionRepository $connections,
        private DestinationRegistry $destinations,
        private LoggerInterface $logger,
        private ?PlannerChannelCatalog $channels = null,
    ) {
    }

    /**
     * True when the user explicitly asked to put a result in Nextcloud / a
     * connected folder — not when they merely mentioned a cloud in passing,
     * named a folder as a subject ("draw a folder icon") or said not to save.
     */
    public function userAskedToSaveToFolder(string $text): bool
    {
        $haystack = mb_strtolower($text);
        $mentionsFolder = str_contains($haystack, 'nextcloud')
            || str_contains($haystack, 'owncloud')
            || str_contains($haystack, 'webdav')
            || str_contains($haystack, 'opencloud')
            || str_contains($haystack, 'dropbox')
            || (bool) preg_match('/(?:\b(?:folder|ordner|carpeta|dossier)\b|klasör|one\s?drive|google\s?drive|icloud|sharepoint)/u', $haystack);

        if (!$mentionsFolder) {
            return false;
        }

        return (bool) preg_match('/\b(?:'.self::SAVE_VERBS.'|file|ablage|kayde[dt]\w*)\b/u', $haystack)
            && self::namesASavePlace($text);
    }

    /**
     * The cloud a message asks to save to when no folder here takes its files:
     * its name, or '' when no folder is connected at all. Null when the
     * message asks for no save, or a folder takes it. Nothing is sent.
     */
    public function missingFolderFor(int $ownerId, string $text): ?string
    {
        if (!$this->userAskedToSaveToFolder($text)) {
            return null;
        }
        $channel = $this->folderNamedIn($ownerId, $text);
        if (null !== $this->resolveConnection($ownerId, $channel)) {
            return null;
        }

        return is_string($channel) ? $channel : '';
    }

    /**
     * A save with its place, in either order: "save it to my Nextcloud",
     * "in meiner Nextcloud speichern", "Nextcloud'uma kaydet". "Draw a file
     * folder icon" names no place.
     */
    private static function namesASavePlace(string $text): bool
    {
        $verb = '(?<!n\'t\s|n’t\s|\bnot\s|\bnever\s|\bnicht\s)\b(?:'.self::SAVE_VERBS.'|'.self::FILE_VERB.')\b';

        return 1 === preg_match('/'.$verb.'.*?'.self::SAVE_PLACE.'/isu', $text)
            || 1 === preg_match('/'.self::SAVE_PLACE.'\S*\s+(?:\S+\s+){0,4}?'.$verb.'/isu', $text)
            || 1 === preg_match('/(?:next\s?cloud|owncloud|opencloud|dropbox|klasör)\S*\s+(?:\S+\s+){0,2}?'.self::TR_SAVE.'/iu', $text)
            || 1 === preg_match('/\b'.self::TR_SAVE.'\s+(?:\S+\s+){0,2}?\S*?(?:next\s?cloud|owncloud|opencloud|dropbox|klasör)/iu', $text);
    }

    /**
     * Where {@see self::send()} puts a file when only the message says so: the
     * id of the folder of the cloud it names. A cloud that is not connected
     * comes back by its name, so the save fails and says so instead of going
     * to another cloud. Null when the message names no cloud.
     */
    public function folderNamedIn(int $ownerId, string $text): string|int|null
    {
        $cloud = self::cloudNamedIn($text);
        if (null === $cloud) {
            return null;
        }
        $best = null;
        $bestRank = PHP_INT_MAX;
        foreach ($this->folderConnections($ownerId) as $connection) {
            $rank = $this->rankFor($connection, $cloud);
            if (null !== $rank && $rank < $bestRank) {
                $best = $connection->getId();
                $bestRank = $rank;
            }
        }

        return $best ?? $cloud;
    }

    /**
     * The cloud to save to, written like a channel name: `nextcloud`, `nextcloud-2`.
     */
    private static function cloudNamedIn(string $text): ?string
    {
        // The first place after the verb: "save it to my Dropbox, the original
        // is in my Nextcloud". "Not to Nextcloud" is no place, and "don't
        // save it to Nextcloud" no request.
        $place = '(?<!\bnot\s|\bnicht\s)\b(?:to|into|in|on|im|ins|auf|nach|en|a\s+mi|dans|sur)\s+(?:\p{L}+\s+){0,2}?'.self::CLOUD_NAMES;
        if (1 === preg_match('/(?<!n\'t\s|n’t\s|\bnot\s|\bnever\s)\b(?:'.self::SAVE_VERBS.')\b.*?'.$place.'/isu', $text, $named)) {
            $cloud = $named['cloud'];
        } elseif (preg_match_all('/'.self::CLOUD_NAMES.'/iu', $text, $named)) {
            $cloud = $named['cloud'][array_key_last($named['cloud'])];
        } else {
            return null;
        }

        return mb_strtolower((string) preg_replace('/\s+/', '', $cloud));
    }

    /**
     * How well a folder fits the cloud a person named, 0 is best. Null when it
     * belongs to another cloud.
     */
    private function rankFor(Connection $connection, string $cloud): ?int
    {
        $key = $this->channelKey($connection);
        $product = (string) preg_replace('/-\d+$/', '', $key);
        $baseUrl = $connection->getConfig()['base_url'] ?? null;
        $label = mb_strtolower($connection->getName().' '.(is_string($baseUrl) ? $baseUrl : ''));

        return match (true) {
            $key === $cloud => 0,
            1 === preg_match('/-\d+$/', $cloud) => null,
            $product === $cloud, 'webdav' !== $cloud && str_contains($label, $cloud) => 1,
            Connection::TYPE_DROPBOX === $connection->getType(), !in_array($cloud, self::WEBDAV_CLOUDS, true) => null,
            // The form stores an ownCloud folder as `nextcloud`.
            'owncloud' === $cloud && 'nextcloud' === $product && !str_contains($label, 'nextcloud') => 2,
            // An address that does not tell its product.
            'folder' === $product => 3,
            'webdav' === $cloud => 4,
            default => null,
        };
    }

    /**
     * True when this user has at least one folder channel the planner may name.
     */
    public function hasFolderChannel(int $ownerId): bool
    {
        return [] !== $this->folderConnections($ownerId);
    }

    /**
     * @param list<array{path: string, name?: string}> $files         absolute paths
     * @param int                                      $withinSeconds all files together
     *
     * @return array{ok: bool, message: string, sent: int, places: list<string>, missed: list<string>, connection: string|null, channel: string|null} places: where each saved file is; missed: the names of the others
     */
    public function send(int $ownerId, array $files, string|int|null $channel = null, int $withinSeconds = self::SECONDS_FOR_ALL_FILES): array
    {
        $connection = $this->resolveConnection($ownerId, $channel);
        if (null === $connection) {
            return [
                'ok' => false,
                // A linked cloud that is only read has a name too, but no connection.
                'message' => $this->hasFolderChannel($ownerId)
                    ? sprintf('no folder named "%s" takes files — add it under Settings → Connections', PlannerChannelCatalog::sanitize((string) $channel))
                    : 'no folder is connected — add one under Settings → Connections',
                'sent' => 0,
                'places' => [],
                'missed' => [],
                'connection' => null,
                'channel' => null,
            ];
        }

        $connectionPk = $connection->getId();
        if (null === $connectionPk) {
            return [
                'ok' => false,
                'message' => 'no folder is connected — add one under Settings → Connections',
                'sent' => 0,
                'places' => [],
                'missed' => [],
                'connection' => null,
                'channel' => null,
            ];
        }

        if ([] === $files) {
            return [
                'ok' => false,
                'message' => 'nothing to save: the previous steps produced no file',
                'sent' => 0,
                'places' => [],
                'missed' => [],
                'connection' => $connection->getName(),
                'channel' => $this->channelKey($connection),
            ];
        }

        [$saved, $missed, $lastError] = $this->deliver($connection, $connectionPk, $ownerId, $files, $withinSeconds);
        $sent = count($saved);

        if (0 === $sent) {
            return [
                'ok' => false,
                'message' => 'could not save the file to '.$connection->getName()
                    .(null !== $lastError ? ' ('.$lastError.')' : ''),
                'sent' => 0,
                'places' => [],
                'missed' => $missed,
                'connection' => $connection->getName(),
                'channel' => $this->channelKey($connection),
            ];
        }

        return [
            'ok' => true,
            'message' => $this->savedMessage($saved, $missed, $this->channelKey($connection), $lastError),
            'sent' => $sent,
            'places' => $saved,
            'missed' => $missed,
            'connection' => $connection->getName(),
            'channel' => $this->channelKey($connection),
        ];
    }

    /**
     * @param list<array{path: string, name?: string}> $files
     *
     * @return array{list<string>, list<string>, string|null} where each saved file is, the names of the files not saved, last error
     */
    private function deliver(Connection $connection, int $connectionPk, int $ownerId, array $files, int $withinSeconds): array
    {
        // The connection type doubles as the destination provider id
        // (webdav → WebDavDestinationProvider, dropbox → DropboxDestinationProvider).
        $provider = $this->destinations->get($connection->getType());
        $saved = [];
        $missed = [];
        $lastError = null;
        $until = microtime(true) + $this->withinPhpLimit($withinSeconds);
        $stopped = false;

        foreach ($files as $index => $file) {
            $secondsLeft = (int) ($until - microtime(true));
            $absolute = $file['path'];
            $name = $file['name'] ?? basename($absolute);
            if ($stopped) {
                $missed[] = $name;
                continue;
            }
            if ($secondsLeft < 1) {
                $lastError = 'out of time';
                $stopped = true;
                $missed[] = $name;
                continue;
            }
            if (!is_file($absolute)) {
                $missed[] = $name;
                continue;
            }
            $result = $provider->send(
                new ShareableFile(
                    fileId: $index + 1,
                    ownerId: $ownerId,
                    absolutePath: $absolute,
                    name: $name,
                    sizeBytes: filesize($absolute) ?: 0,
                ),
                ['connection_id' => $connectionPk, 'max_seconds' => $secondsLeft],
            );
            if ($result->ok) {
                $saved[] = \is_string($result->reference) && '' !== $result->reference ? $result->reference : $name;
            } else {
                $missed[] = $name;
                $lastError = $result->code->value;
                $this->logger->warning('RequestedFolderDelivery: upload failed', [
                    'connection_id' => $connectionPk,
                    'file' => $name,
                    'code' => $lastError,
                ]);
                // A server that stopped answering is not asked again: the rest is named as not saved.
                $stopped = DestinationResult::REASON_NO_ANSWER === ($result->context['reason'] ?? null);
            }
        }

        return [$saved, $missed, $lastError];
    }

    /**
     * A web request has a PHP time limit, and an earlier step may have left a
     * shorter one behind. It kills the process without an answer, so the files
     * keep a distance from it. How much of it is already used up cannot be read,
     * so this is no guarantee.
     */
    private function withinPhpLimit(int $seconds): int
    {
        $phpLimit = (int) ini_get('max_execution_time');

        return $phpLimit > 0 ? min($seconds, max(1, $phpLimit - self::SECONDS_BEFORE_PHP_LIMIT)) : $seconds;
    }

    /**
     * Names every file: where each saved one is, and which ones are missing.
     *
     * @param non-empty-list<string> $saved
     * @param list<string>           $missed
     */
    private function savedMessage(array $saved, array $missed, string $where, ?string $lastError): string
    {
        $sent = count($saved);
        if ([] === $missed) {
            return 1 === $sent
                ? 'Saved the file to '.$where.': '.$saved[0].'.'
                : sprintf('Saved %d files to %s: %s.', $sent, $where, implode(', ', $saved));
        }

        return sprintf(
            'Saved only %d of %d files to %s: %s. Not saved: %s%s.',
            $sent,
            $sent + count($missed),
            $where,
            implode(', ', $saved),
            implode(', ', $missed),
            null !== $lastError ? ' ('.$lastError.')' : '',
        );
    }

    /**
     * @return list<Connection>
     */
    public function folderConnections(int $ownerId): array
    {
        $out = [];
        foreach ($this->connections->findByOwner($ownerId) as $connection) {
            if (in_array($connection->getType(), self::FOLDER_TYPES, true)) {
                $out[] = $connection;
            }
        }

        return $out;
    }

    private function resolveConnection(int $ownerId, string|int|null $channel): ?Connection
    {
        $folders = $this->folderConnections($ownerId);
        if ([] === $folders) {
            return null;
        }

        if (is_int($channel) && $channel > 0) {
            foreach ($folders as $connection) {
                if ($connection->getId() === $channel) {
                    return $connection;
                }
            }

            return null;
        }

        $key = is_string($channel) ? PlannerChannelCatalog::sanitize($channel) : '';
        if ('' !== $key && null !== $this->channels) {
            $named = $this->channels->find($ownerId, $key);
            if (null !== $named && PlannerChannel::KIND_FOLDER === $named->kind) {
                foreach ($folders as $connection) {
                    if ($connection->getId() === $named->connectionId) {
                        return $connection;
                    }
                }
            }
            if (is_numeric($key)) {
                return $this->resolveConnection($ownerId, (int) $key);
            }

            return null;
        }

        if (1 === count($folders)) {
            return $folders[0];
        }

        foreach ($folders as $connection) {
            if ('nextcloud' === $this->channelKey($connection)) {
                return $connection;
            }
        }

        return $folders[0];
    }

    private function channelKey(Connection $connection): string
    {
        $config = $connection->getConfig() ?? [];
        $stored = is_string($config['channel'] ?? null) ? PlannerChannelCatalog::sanitize($config['channel']) : '';

        return '' !== $stored
            ? $stored
            : PlannerChannelCatalog::preferredKey($connection->getType(), $connection->getName(), $config);
    }
}
