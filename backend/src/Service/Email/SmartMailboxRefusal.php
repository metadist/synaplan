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

    /**
     * No Authentication-Results header carries the trusted server ID: the
     * receiving server writes none, or SMART_MAILBOX_TRUSTED_AUTHSERV_ID
     * does not match the ID it writes.
     */
    case NoTrustedVerdict = 'no_trusted_verdict';

    /** A bounce, auto-reply, mailing list, or no-reply sender: answering it starts a mail loop. */
    case AutomaticMail = 'automatic_mail';
}
