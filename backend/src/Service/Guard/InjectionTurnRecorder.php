<?php

declare(strict_types=1);

namespace App\Service\Guard;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Service\File\FileGroupDeletionService;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes a held-back turn into the chat and counts it as a message, so
 * attempts use up the sender's free messages instead of going around them.
 *
 * The inbound text is replaced by a placeholder: chat history goes to the
 * model with every later message, so the attempt would otherwise reach it
 * after all. Its attachments are deleted for the same reason: later turns
 * can list and read the chat's files. The reply is stored like any outgoing
 * message, without the summary refresh (that would hand the turn to a model
 * too).
 */
final readonly class InjectionTurnRecorder
{
    public const PLACEHOLDER = '[Withheld: this message was flagged as a prompt-injection attempt and was not passed to the AI.]';

    public function __construct(
        private EntityManagerInterface $em,
        private RateLimitService $rateLimits,
        private FileGroupDeletionService $files,
    ) {
    }

    /**
     * @param array<string, string> $outgoingMeta channel ids for the reply
     */
    public function record(User $user, string $source, Chat $chat, Message $inbound, InjectionReply $reply, string $outgoingStatus, array $outgoingMeta = []): ?Message
    {
        LegacyUsageWriter::record($this->rateLimits, $user, 'MESSAGES', [
            'provider' => 'guard',
            'model' => 'guard',
            'usage' => [],
            'source' => $source,
            'input_text' => self::PLACEHOLDER,
            'response_text' => $reply->text,
        ]);

        $inbound->setText(self::PLACEHOLDER);
        $inbound->setFileText('');
        $this->dropAttachments($inbound);
        $inbound->setTopic('CHAT');
        $inbound->setLanguage($reply->language);
        $inbound->setStatus('complete');
        $inbound->setMeta('guard_verdict', (string) json_encode([
            'injection' => $reply->verdict->injection,
            'confidence' => $reply->verdict->confidence,
            'category' => $reply->verdict->category,
        ]));

        $outgoing = null;
        if (!$reply->silent) {
            $outgoing = new Message();
            $outgoing->setUserId($inbound->getUserId());
            $outgoing->setChat($chat);
            $outgoing->setTrackingId($inbound->getTrackingId());
            $outgoing->setProviderIndex($inbound->getProviderIndex());
            $outgoing->setUnixTimestamp(time());
            $outgoing->setDateTime(date('YmdHis'));
            $outgoing->setMessageType($inbound->getMessageType());
            $outgoing->setFile(0);
            $outgoing->setTopic('CHAT');
            $outgoing->setLanguage($reply->language);
            $outgoing->setText($reply->text);
            $outgoing->setDirection('OUT');
            $outgoing->setStatus($outgoingStatus);
            $this->em->persist($outgoing);
            $this->em->flush();

            $outgoing->setMeta('guard_reply', $reply->variant);
            foreach ($outgoingMeta as $key => $value) {
                $outgoing->setMeta($key, $value);
            }
        }

        $chat->updateTimestamp();
        $this->em->flush();

        return $outgoing;
    }

    private function dropAttachments(Message $inbound): void
    {
        foreach ($inbound->getFiles()->toArray() as $file) {
            $inbound->removeFile($file);
            $this->files->deleteFile($file->getUserId(), $file);
        }
        $inbound->setFile(0);
    }
}
