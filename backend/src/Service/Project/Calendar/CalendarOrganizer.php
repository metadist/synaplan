<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property;

/**
 * Who organizes an event, as a hash and never as an address (§0 #224,
 * #225). It tells two events with one UID apart; it proves nothing, since
 * whoever has the invitation can copy it.
 */
final class CalendarOrganizer
{
    /** What Google and Outlook write when they do not say who it is. */
    private const NOBODY = ['', 'unknownorganizer@calendar.google.com', 'invalid:nomail'];

    private function __construct()
    {
    }

    /** The SHA-256 of the address, however it is spelled; null when the event names nobody. */
    public static function hash(VEvent $event): ?string
    {
        $organizer = $event->__get('ORGANIZER');
        if (!$organizer instanceof Property) {
            return null;
        }
        $address = self::plain((string) $organizer);
        $email = self::plain((string) $organizer['EMAIL']);
        // Apple names its own server and puts the address beside it (RFC 7986).
        if (!str_contains($address, '@') && str_contains($email, '@')) {
            $address = $email;
        }

        return \in_array($address, self::NOBODY, true) ? null : hash('sha256', $address);
    }

    private static function plain(string $address): string
    {
        return trim((string) preg_replace('/^mailto:/', '', mb_strtolower(trim($address), 'UTF-8')));
    }
}
