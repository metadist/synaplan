<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * Why the smart mailbox leaves a fetched email unanswered.
 */
enum SmartMailboxRefusal: string
{
    /** The receiving mail server did not confirm that the From domain sent the email. */
    case UnauthenticatedSender = 'unauthenticated_sender';

    /** A bounce, auto-reply, mailing list, or no-reply sender: answering it starts a mail loop. */
    case AutomaticMail = 'automatic_mail';
}
