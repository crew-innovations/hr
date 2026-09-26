<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Thrown when a change would silently alter a finalized payroll period.
 */
class PayrollLockedException extends BusinessRuleException
{
    public function __construct(public readonly string $period, string $message = '')
    {
        parent::__construct($message !== '' ? $message
            : 'This payroll has already been finalized. Changing attendance may affect the finalized payroll. '
              . 'An authorised user must reopen the ' . period_label($period) . ' payroll before changes can be made.');
    }
}
