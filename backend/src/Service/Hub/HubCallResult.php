<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Entity\Approval;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use Symfony\Component\HttpFoundation\Response;

/**
 * How one hub call ended, in the shape both ways in pass on: the REST API as
 * JSON, the MCP server as a tool result.
 */
final readonly class HubCallResult
{
    public const DONE = 'done';
    public const APPROVAL_REQUIRED = 'approval_required';
    public const REFUSED = 'refused';
    public const REJECTED = 'rejected';
    public const NOT_FOUND = 'not_found';
    public const INVALID = 'invalid';
    public const RATE_LIMITED = 'rate_limited';
    public const FAILED = 'failed';
    public const TIMED_OUT = 'timed_out';

    /**
     * @param list<array<string, mixed>> $content    the service's content blocks (MCP), or one text block
     * @param mixed                      $structured the service's structured result, null when it sent none
     * @param bool                       $isError    the service answered and reported an error
     */
    public function __construct(
        public string $status,
        public string $tool,
        public string $text = '',
        public array $content = [],
        public mixed $structured = null,
        public bool $isError = false,
        public ?Approval $approval = null,
        public int $retryAfter = 0,
    ) {
    }

    public static function fromOutcome(ToolOutcome $outcome, HubTool $tool): self
    {
        if (ToolOutcomeKind::NeedsApproval === $outcome->kind) {
            return new self(self::APPROVAL_REQUIRED, $tool->name, $outcome->resultText, approval: $outcome->approval);
        }
        if (ToolOutcomeKind::Refused === $outcome->kind) {
            return new self(self::REFUSED, $tool->name, $outcome->resultText);
        }
        $details = $outcome->details;
        if (ToolOutcomeKind::TimedOut === $outcome->kind || true === ($details['timedOut'] ?? false)) {
            return new self(self::TIMED_OUT, $tool->name, $outcome->resultText);
        }
        // The call never reached a tool result: the service is unreachable or refused the sign-in.
        if (true === ($details['transport'] ?? false) || true === ($details['unavailable'] ?? false) || true === ($details['missing'] ?? false)) {
            return new self(self::FAILED, $tool->name, $outcome->resultText);
        }
        if (HubSharing::KIND_CUSTOM === $tool->service->kind) {
            $status = is_int($details['status'] ?? null) ? $details['status'] : null;
            // No HTTP answer at all: the request could not be built or the service was not reached.
            if (null === $status && ToolOutcomeKind::Failed === $outcome->kind) {
                return new self(self::FAILED, $tool->name, $outcome->resultText);
            }
            $failed = ToolOutcomeKind::Failed === $outcome->kind || (null !== $status && ($status < 200 || $status >= 300));

            return new self(self::DONE, $tool->name, $outcome->resultText, [['type' => 'text', 'text' => $outcome->resultText]], null === $status ? null : [
                'status' => $status,
                'fields' => is_array($details['fields'] ?? null) ? $details['fields'] : [],
            ], $failed);
        }

        $content = [];
        foreach (is_array($details['content'] ?? null) ? $details['content'] : [] as $block) {
            if (is_array($block)) {
                $content[] = $block;
            }
        }
        if ([] === $content && '' !== $outcome->resultText) {
            $content[] = ['type' => 'text', 'text' => $outcome->resultText];
        }

        return new self(self::DONE, $tool->name, $outcome->resultText, $content, $details['structured'] ?? null, ToolOutcomeKind::Failed === $outcome->kind);
    }

    /**
     * The call waits for the person: they approve it in Synaplan, then the
     * client asks again with the same tool and arguments.
     */
    public static function waiting(HubTool $tool, Approval $approval): self
    {
        return new self(self::APPROVAL_REQUIRED, $tool->name, sprintf(
            'This call needs the approval of the person in Synaplan (approval #%d, under Approvals). Call %s again with the same arguments once it is approved.',
            (int) $approval->getId(),
            $tool->name,
        ), approval: $approval);
    }

    public static function rejected(HubTool $tool, Approval $approval): self
    {
        return new self(self::REJECTED, $tool->name, sprintf(
            'The person rejected this call in Synaplan (approval #%d). It does not run with these arguments.',
            (int) $approval->getId(),
        ), approval: $approval);
    }

    public function httpStatus(): int
    {
        return match ($this->status) {
            self::DONE => Response::HTTP_OK,
            self::APPROVAL_REQUIRED => Response::HTTP_ACCEPTED,
            self::REFUSED, self::REJECTED => Response::HTTP_FORBIDDEN,
            self::NOT_FOUND => Response::HTTP_NOT_FOUND,
            self::INVALID => Response::HTTP_UNPROCESSABLE_ENTITY,
            self::RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
            self::TIMED_OUT => Response::HTTP_GATEWAY_TIMEOUT,
            default => Response::HTTP_BAD_GATEWAY,
        };
    }

    /**
     * @return array{success: bool, status: string, tool: string, isError: bool, text: string, content: list<array<string, mixed>>, structuredContent: mixed, approval: array{id: int, status: string, expiresAt: int}|null, retryAfter: int|null}
     */
    public function toArray(): array
    {
        return [
            'success' => self::DONE === $this->status,
            'status' => $this->status,
            'tool' => $this->tool,
            'isError' => $this->isError,
            'text' => $this->text,
            'content' => $this->content,
            'structuredContent' => $this->structured,
            'approval' => null === $this->approval ? null : self::approvalArray($this->approval),
            'retryAfter' => self::RATE_LIMITED === $this->status ? $this->retryAfter : null,
        ];
    }

    /**
     * @return array{id: int, status: string, expiresAt: int}
     */
    public static function approvalArray(Approval $approval): array
    {
        return ['id' => (int) $approval->getId(), 'status' => $approval->getStatus(), 'expiresAt' => $approval->getExpiresAt()];
    }
}
