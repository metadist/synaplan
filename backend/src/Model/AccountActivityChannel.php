<?php

declare(strict_types=1);

namespace App\Model;

/**
 * How an account was last active, as stored in BUSER.BLASTACTIVEVIA.
 */
enum AccountActivityChannel: string
{
    /** The case values, for the OpenAPI enum. */
    public const VALUES = ['web', 'app', 'desktop', 'api', 'mcp', 'email', 'whatsapp', 'telegram'];

    /** The web app: a sign-in, a token refresh or a call with the session. */
    case Web = 'web';

    /** The mobile app, told apart from a browser by its user agent. */
    case App = 'app';

    /** Synaplan Desktop, with the key a paired computer received. */
    case Desktop = 'desktop';

    /** An API key, or a connected cloud acting for the person. */
    case Api = 'api';

    /** The MCP endpoint, whatever credential it was called with. */
    case Mcp = 'mcp';

    /** A mail the account sent to Synaplan. */
    case Email = 'email';

    /** A WhatsApp message from the account's number. */
    case WhatsApp = 'whatsapp';

    /** A message to the account's own Telegram bot. */
    case Telegram = 'telegram';
}
