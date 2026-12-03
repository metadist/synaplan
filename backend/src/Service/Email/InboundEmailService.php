<?php

namespace App\Service\Email;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Inbound Email Service.
 *
 * Handles fetching emails from Mailhog (development) or the smart mailbox over
 * IMAP (production; Gmail unless SMART_MAILBOX_IMAP_* says otherwise) and
 * forwarding them to the email webhook for smart-address processing.
 */
final readonly class InboundEmailService
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private InboundEmailRelayAuth $relayAuth,
        private string $mailhogApiUrl = 'http://mailhog:8025/api/v2',
        private ?string $gmailUsername = null,
        private ?string $gmailPassword = null,
        private bool $requireAuthenticatedSender = true,
        private SmartMailboxScreen $screen = new SmartMailboxScreen(),
        private SmartMailboxConfig $config = new SmartMailboxConfig(),
        private SmartEmailHelper $smartEmails = new SmartEmailHelper(),
    ) {
    }

    /**
     * Fetch emails from Mailhog API.
     */
    public function fetchMailhogEmails(int $limit = 50): array
    {
        try {
            $response = $this->httpClient->request('GET', "{$this->mailhogApiUrl}/messages", [
                'query' => ['limit' => $limit],
            ]);

            $data = $response->toArray();

            return $data['items'] ?? [];
        } catch (\Exception $e) {
            $this->logger->error('Failed to fetch emails from Mailhog', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Parse Mailhog message format.
     */
    public function parseMailhogMessage(array $message): array
    {
        $headers = $message['Content']['Headers'] ?? [];
        $body = $message['Content']['Body'] ?? '';

        // Extract 'To' address
        $toAddresses = $headers['To'] ?? [];
        $toEmail = '';
        if (!empty($toAddresses) && is_array($toAddresses[0])) {
            $toEmail = $toAddresses[0];
        } elseif (!empty($toAddresses)) {
            // Parse "Name <email@domain.com>" format
            if (preg_match('/<([^>]+)>/', $toAddresses[0], $matches)) {
                $toEmail = $matches[1];
            } else {
                $toEmail = $toAddresses[0];
            }
        }

        // Extract 'From' address
        $fromAddresses = $headers['From'] ?? [];
        $fromEmail = '';
        if (!empty($fromAddresses) && is_array($fromAddresses[0])) {
            $fromEmail = $fromAddresses[0];
        } elseif (!empty($fromAddresses)) {
            if (preg_match('/<([^>]+)>/', $fromAddresses[0], $matches)) {
                $fromEmail = $matches[1];
            } else {
                $fromEmail = $fromAddresses[0];
            }
        }

        // Subject
        $subject = $headers['Subject'][0] ?? '(no subject)';

        // Message ID
        $messageId = $headers['Message-ID'][0] ?? null;

        // In-Reply-To (for threading)
        $inReplyTo = $headers['In-Reply-To'][0] ?? null;

        return [
            'id' => $message['ID'] ?? null,
            'from' => $fromEmail,
            'to' => $toEmail,
            'subject' => $subject,
            'body' => $body,
            'message_id' => $messageId,
            'in_reply_to' => $inReplyTo,
            'raw' => $message,
        ];
    }

    /**
     * Send email to webhook for processing.
     */
    public function forwardToWebhook(array $emailData, string $webhookUrl): array
    {
        try {
            // The webhook only takes mail from a trusted relay; the signature covers these exact bytes.
            $body = json_encode([
                'from' => $emailData['from'],
                'to' => $emailData['to'],
                'subject' => $emailData['subject'],
                'body' => $emailData['body'],
                'message_id' => $emailData['message_id'],
                'in_reply_to' => $emailData['in_reply_to'],
            ], JSON_THROW_ON_ERROR);
            $response = $this->httpClient->request('POST', $webhookUrl, [
                'body' => $body,
                'headers' => ['Content-Type' => 'application/json'] + $this->relayAuth->headers($body),
            ]);

            return [
                'success' => true,
                'status_code' => $response->getStatusCode(),
                'response' => $response->toArray(),
            ];
        } catch (\Exception $e) {
            $this->logger->error('Failed to forward email to webhook', [
                'email_id' => $emailData['id'] ?? 'unknown',
                'from' => $emailData['from'] ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Delete email from Mailhog.
     */
    public function deleteMailhogMessage(string $messageId): bool
    {
        try {
            $response = $this->httpClient->request('DELETE', "{$this->mailhogApiUrl}/messages/{$messageId}");

            return 200 === $response->getStatusCode();
        } catch (\Exception $e) {
            $this->logger->error('Failed to delete Mailhog message', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Process all pending emails from Mailhog (development) or the IMAP smart mailbox (production).
     */
    public function processMailhogEmails(string $webhookUrl, bool $deleteAfterProcessing = true): array
    {
        // Use the IMAP mailbox first if credentials are available
        if (!empty($this->gmailUsername) && !empty($this->gmailPassword)) {
            return $this->processImapEmails($webhookUrl, $deleteAfterProcessing);
        }

        $this->logger->debug('Smart mailbox credentials not available, using Mailhog', [
            'has_username' => !empty($this->gmailUsername),
            'has_password' => !empty($this->gmailPassword),
        ]);

        // Fallback to Mailhog for development
        $messages = $this->fetchMailhogEmails();
        $results = [
            'total' => count($messages),
            'processed' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($messages as $message) {
            $emailData = $this->parseMailhogMessage($message);

            // Only process emails to smart@ or smart+*@ an accepted domain
            if (!$this->isValidDestination($emailData['to'])) {
                $this->logger->debug('Skipping email to invalid destination', [
                    'to' => $emailData['to'],
                ]);
                continue;
            }

            $this->logger->info('Processing email from Mailhog', [
                'id' => $emailData['id'],
                'from' => $emailData['from'],
                'to' => $emailData['to'],
                'subject' => $emailData['subject'],
            ]);

            $result = $this->forwardToWebhook($emailData, $webhookUrl);

            if ($result['success']) {
                ++$results['processed'];

                // Delete message from Mailhog if requested
                if ($deleteAfterProcessing && !empty($emailData['id'])) {
                    $this->deleteMailhogMessage($emailData['id']);
                }
            } else {
                ++$results['failed'];
                $results['errors'][] = [
                    'email' => $emailData['from'],
                    'error' => $result['error'] ?? 'Unknown error',
                ];
            }
        }

        return $results;
    }

    /**
     * Fetch and process emails from the smart mailbox over IMAP
     * (SMART_MAILBOX_IMAP_*, Gmail by default).
     */
    private function processImapEmails(string $webhookUrl, bool $deleteAfterProcessing = true): array
    {
        if (!function_exists('imap_open')) {
            $this->logger->error('IMAP extension not available');

            return [
                'total' => 0,
                'processed' => 0,
                'failed' => 0,
                'errors' => ['IMAP extension not available'],
            ];
        }

        $results = [
            'total' => 0,
            'processed' => 0,
            'failed' => 0,
            'refused' => 0,
            'unverified' => 0,
            'authserv_ids_found' => [],
            'errors' => [],
        ];

        $connection = null;

        try {
            // Settle every setting before the first email is touched, so a typo never marks mail as read.
            $mailbox = $this->config->imapMailbox();
            $this->config->domains();
            $this->config->trustedAuthservId();
            $this->logger->info('Using IMAP for the smart mailbox', ['host' => $this->config->imapHost(), 'username' => $this->gmailUsername]);

            $connection = @imap_open($mailbox, (string) $this->gmailUsername, (string) $this->gmailPassword, 0);

            if (!$connection) {
                $errors = imap_errors();
                throw new \Exception('IMAP connection failed: '.implode(', ', $errors ?: ['Unknown error']));
            }

            $messages = $this->unseenSmartMessages($connection);
            $results['total'] = count($messages);

            foreach ($messages as $msgNumber) {
                $this->processImapMessage($connection, $msgNumber, $webhookUrl, $deleteAfterProcessing, $results);
            }

            if ($deleteAfterProcessing && [] !== $messages) {
                imap_expunge($connection);
            }
        } catch (\Exception $e) {
            $this->logger->error('Failed to process smart mailbox emails', [
                'error' => $e->getMessage(),
            ]);
            $results['errors'][] = [
                'email' => 'system',
                'error' => $e->getMessage(),
            ];
        } finally {
            // Always close connection to prevent resource leaks
            if ($connection) {
                imap_close($connection);
            }
        }

        return $results;
    }

    /**
     * Unread messages to a smart address, oldest first.
     *
     * IMAP matches TO as a substring, so `smart@DOMAIN` misses
     * `smart+keyword@DOMAIN`; a second search for `smart+` finds those. The
     * c-client search has no OR, so every term is its own search.
     * smartRecipient() drops what does not match exactly.
     *
     * @return list<int>
     */
    private function unseenSmartMessages(\IMAP\Connection $connection): array
    {
        $terms = [...$this->smartEmails->baseAddresses(), SmartEmailHelper::LOCAL_PART.'+'];

        $messages = [];
        foreach ($terms as $term) {
            foreach (imap_search($connection, 'UNSEEN TO "'.$term.'"') ?: [] as $msgNumber) {
                $messages[$msgNumber] = $msgNumber;
            }
        }
        ksort($messages);

        return array_values($messages);
    }

    /**
     * Screens one message and forwards it to the webhook when it may be answered.
     *
     * @param array<string, mixed> $results counters of the current run
     */
    private function processImapMessage(\IMAP\Connection $connection, int $msgNumber, string $webhookUrl, bool $deleteAfterProcessing, array &$results): void
    {
        try {
            $header = imap_headerinfo($connection, $msgNumber);

            // Validate from header exists
            if (false === $header || !isset($header->from[0]->mailbox, $header->from[0]->host)) {
                $this->logger->warning('Skipping email - invalid FROM header', [
                    'message_number' => $msgNumber,
                ]);

                return;
            }

            // Mail to another address stays untouched: the mailbox may serve more than Synaplan.
            $toEmail = $this->smartRecipient($header);
            if (null === $toEmail) {
                $this->logger->debug('Skipping email - not to smart address');

                return;
            }

            $fromEmail = $header->from[0]->mailbox.'@'.$header->from[0]->host;
            $rawHeaders = (string) imap_fetchheader($connection, $msgNumber);
            $refusal = $this->screen->refusal($rawHeaders, $fromEmail, $this->requireAuthenticatedSender);
            if (null !== $refusal) {
                $this->recordRefusal($refusal, $fromEmail, $rawHeaders, $results);
                // No answer goes out: it would reach a forged address or feed a mail loop.
                imap_setflag_full($connection, (string) $msgNumber, '\\Seen');

                return;
            }

            $emailData = [
                'id' => (string) $msgNumber,
                'from' => $fromEmail,
                'to' => $toEmail,
                'subject' => $header->subject ?? '(no subject)',
                'body' => $this->extractEmailBody($connection, $msgNumber),
                'message_id' => $header->message_id ?? null,
                'in_reply_to' => $header->in_reply_to ?? null,
            ];

            $this->logger->info('Processing email from the smart mailbox', [
                'from' => $fromEmail,
                'to' => $toEmail,
                'subject' => $emailData['subject'],
            ]);

            $result = $this->forwardToWebhook($emailData, $webhookUrl);

            if ($result['success']) {
                ++$results['processed'];

                // Mark as read (or delete if configured)
                if ($deleteAfterProcessing) {
                    imap_delete($connection, (string) $msgNumber);
                } else {
                    imap_setflag_full($connection, (string) $msgNumber, '\\Seen');
                }

                return;
            }

            ++$results['failed'];
            $results['errors'][] = [
                'email' => $fromEmail,
                'error' => $result['error'] ?? 'Unknown error',
            ];
            // Mark as read anyway to prevent infinite retry loops
            imap_setflag_full($connection, (string) $msgNumber, '\\Seen');
        } catch (\Exception $e) {
            ++$results['failed'];
            $results['errors'][] = [
                'email' => 'unknown',
                'error' => $e->getMessage(),
            ];
            $this->logger->error('Failed to process email from IMAP', [
                'message_number' => $msgNumber,
                'error' => $e->getMessage(),
            ]);
            // Mark as read to prevent infinite retry loops
            imap_setflag_full($connection, (string) $msgNumber, '\\Seen');
        }
    }

    /**
     * Counts and logs an email the smart mailbox leaves unanswered. A missing
     * verdict of the trusted server is most often a wrong setting, so its
     * log names the setting and the server IDs the email carried.
     *
     * @param array<string, mixed> $results counters of the current run
     */
    private function recordRefusal(SmartMailboxRefusal $refusal, string $fromEmail, string $rawHeaders, array &$results): void
    {
        ++$results['refused'];

        if (SmartMailboxRefusal::NoTrustedVerdict !== $refusal) {
            $this->logger->warning('Smart mailbox left an email unanswered', ['from' => $fromEmail, 'reason' => $refusal->value]);

            return;
        }

        $found = $this->screen->authservIds($rawHeaders);
        ++$results['unverified'];
        $results['authserv_ids_found'] = array_values(array_unique([...$results['authserv_ids_found'], ...$found]));
        $this->logger->warning('Smart mailbox left an email unanswered: no Authentication-Results header from the trusted mail server. Set SMART_MAILBOX_TRUSTED_AUTHSERV_ID to the server ID your receiving mail server writes; a server that writes no Authentication-Results header cannot be used with the sender check.', [
            'from' => $fromEmail,
            'reason' => $refusal->value,
            'trusted_authserv_id' => $this->config->trustedAuthservId(),
            'authserv_ids_found' => $found,
        ]);
    }

    /**
     * The first smart address among the To recipients, or null when there is none.
     */
    private function smartRecipient(object $header): ?string
    {
        foreach ($header->to ?? [] as $to) {
            if (!isset($to->mailbox, $to->host)) {
                continue;
            }
            $address = $to->mailbox.'@'.$to->host;
            if ($this->smartEmails->isValidSmartAddress($address)) {
                return $address;
            }
        }

        return null;
    }

    /**
     * Extract email body from IMAP message.
     */
    private function extractEmailBody($connection, int $msgNumber): string
    {
        $structure = imap_fetchstructure($connection, $msgNumber);

        // Single part message
        if (!isset($structure->parts)) {
            $body = imap_body($connection, $msgNumber);
            $decoded = $this->decodeEmailBody($body, $structure->encoding ?? 0);

            // Ensure UTF-8 encoding
            if (!mb_check_encoding($decoded, 'UTF-8')) {
                $decoded = mb_convert_encoding($decoded, 'UTF-8', 'ISO-8859-1');
            }

            return $decoded;
        }

        // Multipart message - extract text/plain or text/html
        $textPlain = '';
        $textHtml = '';

        foreach ($structure->parts as $partNumber => $part) {
            $partBody = imap_fetchbody($connection, $msgNumber, (string) ($partNumber + 1));
            $mimeType = $this->getMimeType($part);

            if ('text/plain' === $mimeType) {
                $decoded = $this->decodeEmailBody($partBody, $part->encoding ?? 0);
                // Ensure UTF-8 encoding
                if (!mb_check_encoding($decoded, 'UTF-8')) {
                    $decoded = mb_convert_encoding($decoded, 'UTF-8', 'ISO-8859-1');
                }
                $textPlain = $decoded;
            } elseif ('text/html' === $mimeType) {
                $decoded = $this->decodeEmailBody($partBody, $part->encoding ?? 0);
                // Ensure UTF-8 encoding
                if (!mb_check_encoding($decoded, 'UTF-8')) {
                    $decoded = mb_convert_encoding($decoded, 'UTF-8', 'ISO-8859-1');
                }
                $textHtml = $decoded;
            }
        }

        // Prefer plain text, fallback to HTML (stripped)
        if (!empty($textPlain)) {
            return $textPlain;
        }

        if (!empty($textHtml)) {
            return strip_tags($textHtml);
        }

        // Fallback: return raw body
        $body = imap_body($connection, $msgNumber);
        if (!mb_check_encoding($body, 'UTF-8')) {
            $body = mb_convert_encoding($body, 'UTF-8', 'ISO-8859-1');
        }

        return $body;
    }

    /**
     * Get MIME type from IMAP body part.
     */
    private function getMimeType(object $part): string
    {
        $primaryType = ['text', 'multipart', 'message', 'application', 'audio', 'image', 'video', 'other'];
        $type = $primaryType[$part->type] ?? 'text';
        $subtype = strtolower($part->subtype ?? 'plain');

        return $type.'/'.$subtype;
    }

    /**
     * Decode email body based on encoding.
     */
    private function decodeEmailBody(string $body, int $encoding): string
    {
        return match ($encoding) {
            1 => imap_8bit($body),           // 8BIT
            2 => imap_binary($body),         // BINARY
            3 => base64_decode($body),       // BASE64
            4 => quoted_printable_decode($body), // QUOTED-PRINTABLE
            default => $body,                // 7BIT or OTHER
        };
    }

    /**
     * Check if email destination is a valid smart address.
     */
    private function isValidDestination(string $email): bool
    {
        return $this->smartEmails->isValidSmartAddress($email);
    }
}
