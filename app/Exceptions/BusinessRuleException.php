<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A rule of the business was violated. The message is safe to show to users.
 *
 * $reasonCode lets the app react to a specific rejection (e.g. 'face_rejected'
 * shows a distinct "Your face was rejected" card) without matching on the text.
 */
class BusinessRuleException extends RuntimeException
{
    public ?string $reasonCode = null;

    public static function withCode(string $message, string $reasonCode): self
    {
        $e = new self($message);
        $e->reasonCode = $reasonCode;
        return $e;
    }
}
