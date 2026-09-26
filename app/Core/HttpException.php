<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

class HttpException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message !== '' ? $message : self::defaultMessage($status), $status);
    }

    public static function defaultMessage(int $status): string
    {
        return match ($status) {
            400 => 'Bad request.',
            401 => 'Authentication required.',
            403 => 'You do not have permission to perform this action.',
            404 => 'The page you are looking for could not be found.',
            405 => 'Method not allowed.',
            419 => 'Your session has expired. Please refresh the page and try again.',
            422 => 'The submitted data is invalid.',
            429 => 'Too many requests. Please wait a moment and try again.',
            default => 'Something went wrong. Please try again later.',
        };
    }
}
