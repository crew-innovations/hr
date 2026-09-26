<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A rule of the business was violated. The message is safe to show to users.
 */
class BusinessRuleException extends RuntimeException
{
}
