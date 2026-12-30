<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Enums;

/**
 * How the invoice of an income recorded in cash was dealt with outside the
 * app. No outcome means it is still to issue.
 */
enum IncomeOutcome: string
{
    case Issued = 'issued';
    case NotDue = 'not_due';

    public function label(): string
    {
        return match ($this) {
            self::Issued => 'Emessa sul portale',
            self::NotDue => 'Non dovuta',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Issued => 'success',
            self::NotDue => 'gray',
        };
    }
}
