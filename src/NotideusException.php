<?php

declare(strict_types=1);

namespace Notideus;

use RuntimeException;

final class NotideusException extends RuntimeException
{
    /**
     * @param array<string, string> $fields
     * @param list<string> $issues
     * @param array<string, mixed> $details
     */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status,
        private readonly ?int $retryAfter = null,
        private readonly ?string $reason = null,
        private readonly array $fields = [],
        private readonly array $issues = [],
        private readonly ?string $filename = null,
        private readonly ?int $index = null,
        private readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    /**
     * Admin-provided note, present on account_suspended errors.
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * The request fields that were rejected, each mapped to a stable code
     * (`error.fields` in the envelope), e.g. `['conditions[0].operator' => 'invalid']`
     * on `invalid_segment` or `['subject' => 'required']` on `broadcast_incomplete`.
     * Empty when the error names no field.
     *
     * @return array<string, string>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * The failed launch checks of a `broadcast_not_ready` error (`error.issues`
     * in the envelope): `no_audience`, `sender_domain_unverified`,
     * `content_empty`, `missing_unsubscribe_link`, `template_deleted`.
     * Empty for every other error.
     *
     * @return list<string>
     */
    public function getIssues(): array
    {
        return $this->issues;
    }

    /**
     * The rejected file of an attachment error (`blocked_type`, `empty`,
     * `invalid_filename`, `invalid_content`, `too_large`): its filename.
     * Null when the error names no file.
     */
    public function getFilename(): ?string
    {
        return $this->filename;
    }

    /**
     * The rejected file's 0-based position in the `attachments` array.
     * Null when the error names no file.
     */
    public function getIndex(): ?int
    {
        return $this->index;
    }

    /**
     * Anything else the API says about the error, by name: `left`, `included`,
     * `needed` and `resets_at` on `wa_allowance_reached`, for example.
     * Empty when it says nothing more.
     *
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
