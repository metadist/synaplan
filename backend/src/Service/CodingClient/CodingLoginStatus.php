<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

/** Where one `kilo auth login` stands. */
enum CodingLoginStatus: string
{
    /** The terminal waits and nobody has decided yet. */
    case Waiting = 'waiting';
    /** Allowed; the terminal has not fetched its key yet. */
    case Approved = 'approved';
    /** The terminal has its key. */
    case Connected = 'connected';
    case Denied = 'denied';
    /** No terminal waits with this code: it stopped, took too long, or never existed. */
    case Expired = 'expired';
}
