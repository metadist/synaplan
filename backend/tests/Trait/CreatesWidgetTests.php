<?php

declare(strict_types=1);

namespace App\Tests\Trait;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;

/**
 * A widget with sessions that hold a chat, a question and an uploaded file,
 * for the tests that delete them. Uses {@see CreatesTestEntities}.
 */
trait CreatesWidgetTests
{
    private function widgetOf(User $owner): Widget
    {
        $widget = (new Widget())
            ->setOwnerId((int) $owner->getId())
            ->setOwner($owner)
            ->setName('Test widget')
            ->setTaskPromptTopic('general')
            ->setConfig(['allowFileUpload' => true]);

        return $this->persistEntity($widget);
    }

    private function chatOf(User $owner, string $source = 'widget'): Chat
    {
        $chat = $this->persistEntity((new Chat())->setUserId((int) $owner->getId())->setSource($source)->setTitle('Chat'));
        $this->persistEntity((new Message())
            ->setUserId((int) $owner->getId())
            ->setChat($chat)
            ->setTrackingId(time())
            ->setProviderIndex('WIDGET')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WDGT')
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText('Question')
            ->setDirection('IN')
            ->setStatus('complete'));

        return $chat;
    }

    private function sessionOn(Widget $widget, string $sessionId, ?Chat $chat, int $lastMessage): WidgetSession
    {
        $session = (new WidgetSession())
            ->setWidgetId($widget->getWidgetId())
            ->setSessionId($sessionId)
            ->setChatId($chat?->getId())
            ->setLastMessage($lastMessage)
            ->setCreated($lastMessage);

        return $this->persistEntity($session);
    }

    /**
     * @return array{File, string} the row and the path of its bytes
     */
    private function uploadIn(WidgetSession $session): array
    {
        $relative = 'widget-test/'.bin2hex(random_bytes(6)).'.txt';
        $absolute = static::getContainer()->getParameter('app.upload_dir').'/'.$relative;
        if (!is_dir(\dirname($absolute))) {
            mkdir(\dirname($absolute), 0o775, true);
        }
        file_put_contents($absolute, 'Order 4711');

        $file = $this->persistEntity((new File())
            ->setUserId(0)
            ->setUserSessionId((int) $session->getId())
            ->setFilePath($relative)
            ->setFileType('txt')
            ->setFileName('order.txt')
            ->setFileSize(10)
            ->setFileMime('text/plain')
            ->setFileText('Order 4711')
            ->setStatus('extracted')
            ->setCreatedAt(time()));

        return [$file, $absolute];
    }

    /**
     * @param class-string $class
     */
    private function isStored(string $class, ?int $id): bool
    {
        $this->em->clear();

        return null !== $id && null !== $this->em->find($class, $id);
    }
}
