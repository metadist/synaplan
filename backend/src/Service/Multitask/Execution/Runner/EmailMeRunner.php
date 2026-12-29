<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Entity\Message;
use App\Repository\UserRepository;
use App\Service\Email\InternalEmailService;
use App\Service\Microsoft\M365MailSender;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\StepApprovalGate;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;
use App\Service\Tool\Source\SkillToolSource;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `email_me` runner — mails the assembled task results to the ACCOUNT OWNER as
 * one multi-MIME email (text + attachments produced by upstream nodes). No
 * model call; pure side-channel delivery.
 *
 * Transport: when the owner has a connected Microsoft 365 account whose
 * consent includes `Mail.Send`, the mail is sent FROM their own mailbox via
 * {@see M365MailSender} (it lands in their Outlook Sent items — the "email
 * write with Microsoft Office" path). Otherwise, and whenever the Graph send
 * fails, the system-SMTP {@see InternalEmailService} path delivers instead —
 * the user always gets their mail.
 *
 * Inputs (resolved like {@see ComposeReplyRunner}):
 *   - `text`        : string (typically "$nX.text")
 *   - `attachments` : list of upstream file descriptors (["$nX.file", ...])
 *
 * Guards: the owner must exist, have a real (non-placeholder) address, and be
 * email-verified — otherwise the node fails with a clear reason while the rest
 * of the plan (including the chat reply) is unaffected, because `compose_reply`
 * never depends on this node.
 */
final readonly class EmailMeRunner implements TaskRunner
{
    /** Channel placeholder addresses (anonymous_*@…, whatsapp_*@…) are never mailable. */
    private const PLACEHOLDER_DOMAIN = '@synaplan.local';

    public function __construct(
        private InternalEmailService $emailService,
        private UserRepository $userRepository,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private ?M365MailSender $m365MailSender = null,
        private string $uploadDir = '/var/www/backend/var/uploads',
        private ?StepApprovalGate $approvalGate = null,
    ) {
    }

    public function supportedCapabilities(): array
    {
        return [Capability::EmailMe];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(Capability::EmailMe, 'Email the results to the account owner as one multi-part mail (text + attachments from other nodes). ONLY when the user explicitly asks to be mailed/emailed the result ("mail it to me", "send it to my email"). Inputs: text, attachments. Never the reply node.'),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        $userId = $context->userId ?? Message::personOf($context->message);
        $user = $this->userRepository->find($userId);
        if (null === $user) {
            return NodeResult::failed('account owner not found');
        }

        $address = trim($user->getMail());
        if ('' === $address || str_ends_with(strtolower($address), self::PLACEHOLDER_DOMAIN)) {
            return NodeResult::failed('no email address on this account — sign in with a registered account to use "mail it to me"');
        }
        if (!$user->isEmailVerified()) {
            return NodeResult::failed('the account email address is not verified yet');
        }

        $inputs = $context->resolveInputs($node);

        $text = array_key_exists('text', $node->inputs) ? ($inputs['text'] ?? '') : $this->previousText($node, $context);
        if (is_array($text)) {
            $text = implode("\n\n", array_filter($text, 'is_string'));
        }
        $text = is_string($text) ? $text : '';

        $attachments = $this->resolveAttachments($inputs['attachments'] ?? []);

        if ('' === trim($text) && [] === $attachments) {
            return NodeResult::failed('nothing to send: the previous steps produced no content');
        }

        $locale = $this->locale($context);
        $subject = $this->subject($node, $context, $locale);

        $gated = $this->approvalGate?->consult($context, $node, SkillToolSource::nameFor(Capability::EmailMe), [
            'to' => $address,
            'subject' => $subject,
            'body' => $text,
            'files' => implode(', ', array_map(static fn (array $attachment): string => basename($attachment['path']), $attachments)),
        ], deliversToOwner: true);
        if (null !== $gated) {
            return $gated;
        }

        try {
            $this->deliver($userId, $address, $subject, $text, $attachments, $locale);
        } catch (\Throwable $e) {
            $this->logger->warning('EmailMeRunner: delivery failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return NodeResult::failed('email delivery failed: '.$e->getMessage());
        }

        $confirmation = $this->translator->trans(
            'email.task_result.sent_confirmation',
            ['%email%' => $this->maskAddress($address)],
            'emails',
            $locale
        );

        // Surface the confirmation on the task card (and via $nX.text).
        $context->streamChunk($confirmation);

        return NodeResult::ok($confirmation, [], [
            'email_sent_to' => $this->maskAddress($address),
            'attachment_count' => count($attachments),
        ]);
    }

    /**
     * Prefer the owner's own M365 mailbox (`Mail.Send`), fall back to the
     * internal SMTP path on any Graph problem — a mail that lands beats a
     * transport preference.
     *
     * @param list<array{path: string, type: string|null}> $attachments
     */
    private function deliver(int $userId, string $address, string $subject, string $text, array $attachments, string $locale): void
    {
        $text = $this->emailService->withAutomaticAgentNotice($text, $locale);

        if (null !== $this->m365MailSender && $this->m365MailSender->isAvailableFor($userId)) {
            try {
                $this->m365MailSender->sendTaskResultEmail($userId, $address, $subject, $text, $attachments);

                return;
            } catch (\Throwable $e) {
                $this->logger->info('EmailMeRunner: M365 send failed, falling back to internal SMTP', [
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->emailService->sendTaskResultEmail($address, $subject, $text, $attachments);
    }

    /**
     * Prefer an authored `params.subject`, then the Saved Task name so
     * scheduled result mails are distinguishable in the inbox, then the
     * generic translated fallback for planner-generated `email_me` steps.
     */
    private function subject(TaskNode $node, NodeContext $context, string $locale): string
    {
        $param = $this->singleLineSubject($node->params['subject'] ?? null);
        if (null !== $param) {
            return $param;
        }

        $taskName = $this->singleLineSubject($context->options['saved_task_name'] ?? null);
        if (null !== $taskName) {
            return $this->translator->trans(
                'email.task_result.subject_named',
                ['%name%' => $taskName],
                'emails',
                $locale
            );
        }

        return $this->translator->trans('email.task_result.subject', [], 'emails', $locale);
    }

    /**
     * MIME Subject is one header line. CR/LF in an authored subject or Saved
     * Task name would split the header (or make Mailer/Graph reject the send).
     */
    private function singleLineSubject(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $line = trim(str_replace(["\r", "\n"], ' ', $value));
        $collapsed = preg_replace('/ {2,}/', ' ', $line);

        return is_string($collapsed) && '' !== $collapsed ? $collapsed : null;
    }

    /**
     * Resolve upstream file descriptors to absolute paths inside the uploads
     * dir (mirrors WebhookController::resolveUploadAbsolutePath): prefer the
     * descriptor's `local_path` (relative to var/uploads), fall back to
     * stripping the static-serve URL prefix from `path`. Unresolvable or
     * out-of-tree entries are dropped with a warning — one missing file must
     * not sink the whole mail.
     *
     * @return list<array{path: string, type: string|null}>
     */
    private function resolveAttachments(mixed $value): array
    {
        $out = [];
        foreach ($this->flatten($value) as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $absolute = $this->resolveAbsolutePath($candidate);
            if (null !== $absolute) {
                $out[] = [
                    'path' => $absolute,
                    'type' => is_string($candidate['type'] ?? null) ? $candidate['type'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    private function resolveAbsolutePath(array $descriptor): ?string
    {
        $relative = is_string($descriptor['local_path'] ?? null) ? $descriptor['local_path'] : null;

        if (null === $relative || '' === trim($relative)) {
            $servePrefix = '/api/v1/files/uploads/';
            $url = is_string($descriptor['path'] ?? null) ? $descriptor['path'] : null;
            if (null !== $url && str_starts_with($url, $servePrefix)) {
                $relative = substr($url, strlen($servePrefix));
            }
        }

        if (null === $relative || '' === trim($relative)) {
            return null;
        }

        $baseDir = realpath(rtrim($this->uploadDir, '/')) ?: rtrim($this->uploadDir, '/');
        $resolved = realpath($baseDir.'/'.ltrim($relative, '/'));

        $isWithinBaseDir = false !== $resolved
            && (str_starts_with($resolved, $baseDir.DIRECTORY_SEPARATOR) || $resolved === $baseDir);

        if (false === $resolved || !$isWithinBaseDir || !is_file($resolved)) {
            $this->logger->warning('EmailMeRunner: attachment not found or outside uploads dir', [
                'descriptor_path' => $descriptor['path'] ?? null,
                'descriptor_local_path' => $descriptor['local_path'] ?? null,
            ]);

            return null;
        }

        return $resolved;
    }

    /**
     * Flatten one level of nested arrays so both `["$n3.file"]` (each resolving
     * to a descriptor) and a pre-resolved list of descriptors work — same
     * contract as {@see ComposeReplyRunner::flatten()}.
     *
     * @return list<mixed>
     */
    private function flatten(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_array($item) && !isset($item['path'])) {
                foreach ($item as $sub) {
                    $out[] = $sub;
                }
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }

    private function locale(NodeContext $context): string
    {
        $language = $context->classification['language'] ?? null;
        if (is_string($language) && 2 === strlen($language) && 'NN' !== strtoupper($language)) {
            return strtolower($language);
        }

        $messageLanguage = $context->message->getLanguage();

        return ($messageLanguage && 'NN' !== strtoupper($messageLanguage)) ? strtolower($messageLanguage) : 'en';
    }

    /** "alice@example.com" → "a***@example.com" — never echo the full address into chat. */
    private function maskAddress(string $address): string
    {
        $at = strrpos($address, '@');
        if (false === $at || 0 === $at) {
            return '***';
        }

        return substr($address, 0, 1).'***'.substr($address, $at);
    }

    /**
     * A mail step added in the steps editor names no input of its own: it
     * mails the text of the steps it follows (not their files).
     */
    private function previousText(TaskNode $node, NodeContext $context): string
    {
        $parts = [];
        foreach ($node->dependsOn as $id) {
            $text = $context->getResult($id)?->text;
            if (null !== $text && '' !== trim($text)) {
                $parts[] = $text;
            }
        }

        return implode("\n\n", $parts);
    }
}
