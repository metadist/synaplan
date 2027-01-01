<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

/**
 * Another node of the database made the chat a moment ago, and this one does
 * not have it yet. The queue hands the request out again a little later,
 * until the chat is here or counts as deleted ({@see ApiSessionChats::find()}).
 */
final class ApiSessionChatNotHereYetException extends RecoverableMessageHandlingException
{
}
