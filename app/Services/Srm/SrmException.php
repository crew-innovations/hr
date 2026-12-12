<?php

declare(strict_types=1);

namespace App\Services\Srm;

/**
 * A failed SRM API call. Carries the SRM error code and HTTP status so callers can decide
 * what to do (retry, show to HR, treat as "no target", never retry a protected account, …).
 */
final class SrmException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $srmCode,   // BAD_HR_KEY | RATE_LIMITED | VALIDATION_FAILED | UNKNOWN_EMPLOYEE | PROTECTED_ACCOUNT | EMAIL_OF_DELETED_USER | UNAVAILABLE
        public readonly int $httpStatus = 0,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }

    /** 5xx / timeout / network: safe to retry later with backoff. */
    public static function unavailable(string $message): self
    {
        return new self($message, 'UNAVAILABLE', 0, true);
    }
}
